<?php

namespace App\Services\Order;

use App\Models\Cart;
use App\Models\PharmaciesView;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use App\Models\OrderView;
use App\Models\OrderViewJson;
use App\Models\EVO\EvoCommerceOrderStatuses;
use App\Models\EVO\EvoCommerceOrders;
use App\Models\EVO\EvoCommerceOrderProducts;
use App\Models\EVO\EvoCommerceOrderHistory;
use App\Models\EVO\EvoCommerceOrderPayments;
use App\Models\EVO\EvoSystemSetting;

use App\Services\Payment\Bepaid;
use App\Services\Payment\Oplati;
use App\Services\Payment\EripExpresspay;
use App\Services\Pharmacy\PharmacyService;

use App\Services\Cart\CartService;
use App\Http\Dto\Cart\CartDTO;
use App\Http\Dto\Cart\CartDetailedDTO;
use App\Models\ProductInfoViewJson;
use App\Services\Firebase\FirebaseService;

const INACTIVE_STATUSES = [
    'Отменен',
    'Получен',
];

const DELIVERY_TITLES = [
    'Доставка курьером',
    'Доставка по Минску',
    'Доставка по Минскому району',
    'Доставка по Минску (зеленая зона)',
    'По Минскому району (красная зона)',
    'Зелёная зона доставки',
    'Жёлтая зона доставки',
];

const SELF_GET_TITLES = [
    'Самовывоз'
];

class OrderService
{
    const AWAITING_PAY_STATUS = 10;
    const RESERVED_STATUS = 4;
    private const DELIVERY_PRODUCT_ID = 18697039;
    private array $productCache = [];

    public function __construct(
        protected readonly User $User,
        protected readonly CartService $CartService,
        protected readonly OrderViewJson $OrderViewJson,
        protected readonly EvoCommerceOrderStatuses $EvoCommerceOrderStatuses,
        protected readonly EvoCommerceOrders $EvoCommerceOrders,
        protected readonly EvoCommerceOrderProducts $EvoCommerceOrderProducts,
        protected readonly EvoCommerceOrderHistory $EvoCommerceOrderHistory,
        protected readonly EvoCommerceOrderPayments $EvoCommerceOrderPayments,
        protected readonly PharmacyService $PharmacyService,
        protected readonly ProductInfoViewJson $ProductInfoViewJson,
        protected readonly FirebaseService $firebaseService
    ) {}

    public function generateUniqueHash(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s%s%s%s%s%s%s', str_split(bin2hex($data), 4));
    }

    public function pay($payhash): bool
    {
        $payment = $this->EvoCommerceOrderPayments->query()
            ->where('hash', $payhash)
            ->orderBy('id')
            ->first();

        if (!$payment) {
            return false;
        }

        return DB::transaction(function () use ($payment) {
            $locked = $this->EvoCommerceOrderPayments->query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return false;
            }

            $meta = $this->decodePaymentMeta($locked->meta);
            $order = $this->EvoCommerceOrders->query()->whereKey($locked->order_id)->first();
            $fields = [];
            $paymentMethod = null;
            if ($order) {
                $decodedFields = json_decode($order->fields ?? '{}', true);
                $fields = is_array($decodedFields) ? $decodedFields : [];
                $paymentMethod = $fields['payment']['id'] ?? $fields['payment_method'] ?? null;
            }
            $isOnlinePayment = in_array($paymentMethod, ['oplati', 'bepaid', 'erip', 'expresspay_erip'], true);
            $shouldSavePayment = false;

            if ((int) $locked->paid !== 1) {
                $locked->paid = 1;
                $shouldSavePayment = true;

                if ($order && $isOnlinePayment && empty($fields['is_paid'])) {
                    $fields['is_paid'] = true;
                    $fields['online_payment_price'] = round((float) $locked->amount, 2);
                    $order->fields = json_encode($fields, JSON_UNESCAPED_UNICODE);
                    $order->save();
                }
            }

            if ($isOnlinePayment && (($meta['push_notification']['state'] ?? null) !== 'sent')) {
                $pushBefore = $meta['push_notification'] ?? null;
                $this->deliverPaymentPush($order, $meta);
                if (($meta['push_notification'] ?? null) !== $pushBefore) {
                    $locked->meta = json_encode($meta, JSON_UNESCAPED_UNICODE);
                    $shouldSavePayment = true;
                }
            }

            if ($shouldSavePayment) {
                $locked->save();
            }

            return true;
        });
    }

    /**
     * Сохраняет исходную строку, если в meta не объект JSON.
     *
     * @return array<string, mixed>
     */
    private function decodePaymentMeta(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return ['_unparsed_meta' => (string) $raw];
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function deliverPaymentPush(?EvoCommerceOrders $order, array &$meta): void
    {
        $user = ($order && !empty($order->customer_id))
            ? User::query()->find($order->customer_id)
            : null;

        if (!$user || empty($user->fcm_token)) {
            return;
        }

        $result = $this->firebaseService->sendToDevice(
            $user->fcm_token,
            [
                'title' => 'Inlek. Информация о заказе.',
                'body' => 'Ваш заказ оплачен.',
            ]
        );

        if (!empty($result['success'])) {
            $meta['push_notification'] = [
                'state' => 'sent',
                'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'error' => null,
            ];

            return;
        }

        $meta['push_notification'] = [
            'state' => 'failed',
            'sent_at' => null,
            'error' => mb_substr((string) ($result['error'] ?? 'Push сообщение не отправлено.'), 0, 500),
        ];
        Log::error('Не удалось отправить push о проведении оплаты.', [
            'order_id' => $order?->id,
            'error' => $meta['push_notification']['error'],
        ]);
    }

    public function create($orderArray)
    {

            $orderArray['pharmacy_id'] = ($orderArray['pharmacy_id'] == 0) ? PharmaciesView::PHARMACY_ID_FOR_DELIVERY : $orderArray['pharmacy_id'];

            return DB::transaction(function () use ($orderArray) {
                // users → carts до чтения состава. Блокировка держится до commit или отката.
                $this->CartService->lockCanonicalCart((int) auth()->id());

                // Обновляем информацию о пользователе
                $this->updateUserInfo($orderArray);

                // Получаем данные корзины
                $cartData = $this->getCartData($orderArray);
                $this->assertDeliveryExcludesPickupOnlyProducts($orderArray, $cartData);
                if (empty($cartData['products']) || empty($cartData['orderProducts'])) {
                    return false;
                }

                $this->assertDeliveryAllowsProducts($orderArray, $cartData['orderProducts']);

                // Рассчитываем суммы заказа
                $orderCalculations = $this->calculateOrderTotals($cartData, $orderArray);

                if ($orderCalculations['deliverySum'] > 0) {
                    $cartData['orderProducts'][] = $this->buildDeliveryOrderProduct(
                        $orderCalculations['deliverySum'],
                        count($cartData['orderProducts']) + 1,
                        (int) $orderArray['pharmacy_id'],
                    );
                }

                // Создаем заказ
                $orderMeta = $this->createOrder($orderArray, $orderCalculations, $cartData['orderProducts']);
                $orderId = $orderMeta['id'];

                // Сохраняем товары заказа
                $this->saveOrderProducts($orderId, $cartData['orderProducts']);

                // Очищаем корзину
                 $this->clearCartProductsV2($cartData['orderProducts']);

                // Создаем запись в истории
                $this->createOrderHistory($orderId);

                // Статус остаётся 1 («Новый») — так же, как у заказов с сайта.
                // 1С забирает заказы с id_status=1 и сам переводит их в «В обработке».

                // Возвращаем ответ
                return $this->formatOrderResponse(
                    $orderId,
                    $orderArray,
                    $orderCalculations,
                    $cartData['orderProducts'],
                    $orderMeta['created_at'],
                );
            });
    }

    /**
     * Доставка — тот же признак, что в getCartData: способ delivery либо виртуальная аптека.
     * pharmacy_id = 0 к этому моменту уже заменён на 17599997.
     *
     * @param list<array<string, mixed>> $orderProducts
     */
    private function assertDeliveryAllowsProducts(array $orderArray, array $orderProducts): void
    {
        $isDelivery = (int) ($orderArray['pharmacy_id'] ?? 0) === PharmaciesView::PHARMACY_ID_FOR_DELIVERY
            || ($orderArray['delivery'] ?? '') === 'delivery';
        if (!$isDelivery) {
            return;
        }

        $productIds = [];
        foreach ($orderProducts as $product) {
            $productId = (int) ($product['product_id'] ?? 0);
            if ($productId > 0 && $productId !== self::DELIVERY_PRODUCT_ID) {
                $productIds[] = $productId;
            }
        }
        if ($productIds === []) {
            return;
        }

        $restricted = DB::table('product_cache')
            ->whereIn('product_id', array_values(array_unique($productIds)))
            ->get(['product_id', 'is_recipe', 'is_alcohol'])
            ->contains(fn ($row) => $this->catalogFlagIsSet($row->is_recipe) || $this->catalogFlagIsSet($row->is_alcohol));

        if ($restricted) {
            throw ValidationException::withMessages([
                'delivery' => 'Оформление доставки невозможно: в заказе есть товары, доступные только для самовывоза.',
            ]);
        }
    }

    /**
     * Клиент не может включить в доставку товар, которого нет на виртуальном складе,
     * если он при этом есть в реальной аптеке. availability доставки остаётся absent,
     * quantity доставки — 0; подмена pharmacy_id в запросе это не обходит.
     *
     * @param array<string, mixed> $cartData
     */
    private function assertDeliveryExcludesPickupOnlyProducts(array $orderArray, array $cartData): void
    {
        $isDelivery = (int) ($orderArray['pharmacy_id'] ?? 0) === PharmaciesView::PHARMACY_ID_FOR_DELIVERY
            || ($orderArray['delivery'] ?? '') === 'delivery';
        if (!$isDelivery || $cartData === []) {
            return;
        }

        $requested = array_fill_keys(array_map('intval', $orderArray['ids'] ?? []), true);
        $products = $cartData['products']['cart']['products'] ?? [];
        if (!is_array($products)) {
            return;
        }

        foreach ($products as $product) {
            if (!is_array($product)) {
                continue;
            }
            $productId = (int) ($product['product_id'] ?? 0);
            if ($productId <= 0 || !isset($requested[$productId])) {
                continue;
            }
            if ((int) ($product['quantity'] ?? 0) > 0) {
                continue;
            }
            if ($this->productIsInAnotherPharmacy($product)) {
                throw ValidationException::withMessages([
                    'delivery' => 'Оформление доставки невозможно: в заказе есть товары, доступные только для самовывоза.',
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $product
     */
    private function productIsInAnotherPharmacy(array $product): bool
    {
        $info = $product['product_info'] ?? [];
        if (is_string($info) && $info !== '') {
            $decoded = json_decode($info, true);
            $info = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($info)) {
            return false;
        }

        return (int) ($info['other_pharmacy'] ?? 0) === 1;
    }

    private function catalogFlagIsSet(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes'], true);
    }

    private function updateUserInfo(array $orderArray): void
    {
        $user = auth()->user();

        $fields = ['phone', 'first_name', 'last_name', 'email'];

        foreach ($fields as $field) {
            if (empty($user->{$field})) {
                $user->{$field} = $orderArray[$field] ?? null;
            }
        }

        $user->save();
    }

    private function getCartData(array $orderArray): array
    {

        $cartDTO = new CartDetailedDTO(
            pharmacyId: $orderArray['pharmacy_id'],
            deliveryZone: $orderArray['delivery_zone'] ?? null,
            // evo_carts_detailed сплитит промокоды по `|` (не по `,`)
            promocodes: implode('|', $orderArray['promocodes'] ?? [])
        );

        $this->CartService->setUserGeo('', '');

        $isDeliveryPharmacy = (int) $orderArray['pharmacy_id'] === PharmaciesView::PHARMACY_ID_FOR_DELIVERY
            || ($orderArray['delivery'] ?? '') === 'delivery';

        $products = $isDeliveryPharmacy
            ? $this->CartService->getCartDetailedWithoutChoosenPharm($cartDTO)
            : $this->CartService->getCartDetailed($cartDTO);

        if (empty($products)) {
            return [];
        }

        $productIds = array_intersect(
            array_column($products['cart']['products'], 'product_id'),
            $orderArray['ids']
        );

        $productsFullInfo = $this->getProductsInfo($productIds);

        $orderPharmacyId = (int) $orderArray['pharmacy_id'];
        $isDeliveryOrder = $isDeliveryPharmacy
            || ($orderArray['delivery'] ?? '') === 'delivery';

        $position = 1;

        $sum = 0;
        $oldsum = 0;
        $orderProducts = [];

        foreach ($products['cart']['products'] as $product) {
            if (in_array($product['product_id'], $orderArray['ids']) && $product['quantity'] > 0 ) {
                $price = (float)$product['prices']['final_price'];
                $price_old = (float)$product['prices']['price_old'] ?? 0;
                $quantity = $product['quantity'];
                $sum = $sum + $price * $quantity;
                $oldsum = $oldsum + $price_old * $quantity;

                $fullProductInfo = $productsFullInfo->get($product['product_id']);
                $productCharachters = null;
                $productPromocodes = null;

                if ($fullProductInfo) {
                    $productCharachters = $this->safeJsonDecode($fullProductInfo->product_charachters);
                    $productPromocodes = $this->safeJsonDecode($fullProductInfo->promocodes_json);
                }

                $productInfo = $product['product_info'] ?? [];
                $productId = (int) $product['product_id'];
                $oneCMeta = $this->resolveProductOneCMeta($productId, $orderPharmacyId, $isDeliveryOrder);
                $offer = $oneCMeta['offer'];
                $productUid1c = $oneCMeta['product_uid_1c'];
                $pharmacyUid1c = $oneCMeta['pharmacy_uid'];
                $resolvedPharmacyId = $oneCMeta['pharmacy_id'];
                $offerId = (int) ($offer?->id ?? 0);

                if ($productUid1c === '' || $pharmacyUid1c <= 0) {
                    Log::warning('1C metadata missing for mobile order product', [
                        'product_id' => $productId,
                        'order_pharmacy_id' => $orderPharmacyId,
                        'resolved_pharmacy_id' => $resolvedPharmacyId,
                        'product_uid_1c' => $productUid1c,
                        'pharmacy_uid_1c' => $pharmacyUid1c,
                    ]);
                }

                $expirationDate = !empty($offer?->expiration_date)
                    ? trim(str_replace('Годен до ', '', (string) $offer->expiration_date)) ?: null
                    : null;

                $marketingEventId = trim((string) (
                    $product['id_marketingevent']
                    ?? $product['marketing_event_id']
                    ?? $product['marketingEventId']
                    ?? ''
                ));

                $productOptions = [
                    'id' => $offerId,
                    'id_1c' => $productUid1c,
                    'pharmacy_uid_1c' => $pharmacyUid1c,
                    'offer_id' => $offerId,
                    'pharmacy_id' => $resolvedPharmacyId,
                    'product_id' => $productId,
                    'iscancellations' => false,
                    'number_1c' => 0,
                    'price' => $price,
                    'price_old' => $price_old,
                    'expiration_date' => $expirationDate,
                    'image' => $productCharachters['image'] ?? null,
                    'promocodes' => $productPromocodes ?? [],
                    'id_marketingevent' => $marketingEventId,
                    'marketingEventId' => $marketingEventId,
                ];

                if (
                    !$isDeliveryOrder
                    && $orderPharmacyId > 0
                    && $orderPharmacyId !== PharmaciesView::PHARMACY_ID_FOR_DELIVERY
                ) {
                    $productOptions['pickup_pharmacy_id'] = $orderPharmacyId;
                }

                $orderProducts[] = [
                    'product_id' => $productId,
                    'title' => $productInfo['pagetitle']
                        ?? $productInfo['product_title']
                        ?? $productInfo['name']
                        ?? '',
                    'price' => $price,
                    'count' => (int)$quantity,
                    'requested_quantity' => (int)$product['requested_quantity'],
                    'options' => json_encode($productOptions, JSON_UNESCAPED_UNICODE),
                    'meta' => json_encode([
                        'product_info' => $productCharachters,
                        'promocodes_info' => $productPromocodes,
                    ]),
                    'position' => $position,
                    'image' => $productCharachters['image'] ?? null,
                    'promocodes' => $productPromocodes ?? [],
                    'product_info' => $productCharachters,
                ];
                $position++;
            }
        }

        return [
            'products' => $products,
            'orderProducts' => $orderProducts,
            'sum' => $sum,
            'oldsum' => $oldsum,
            'productsFullInfo' => $productsFullInfo
        ];
    }

    private function calculateOrderTotals(array $cartData, array $orderArray): array
    {
        $sum = $cartData['sum'];
        $oldsum = $cartData['oldsum'];

        // Правильный расчет скидки по промокодам
        $promocodesDiscount = $this->calculatePromocodesDiscount($cartData['products'], $orderArray['promocodes'] ?? []);

        // Рассчитываем доставку с учетом скидки по промокоду
        $deliverySum = $this->calculateDeliveryPrice($orderArray, $sum);

        // Итоговая сумма
        $totalSum = $sum + $deliverySum;

        Log::info('Order totals calculated', [
            'original_sum' => $oldsum,
            'promocodes_discount' => $promocodesDiscount,
            'discounted_sum' => $sum,
            'delivery_sum' => $deliverySum,
            'total_sum' => $totalSum
        ]);

        return [
            'sum' => $sum,
            'oldsum' => $oldsum,
            'promocodesDiscount' => $promocodesDiscount,
            'deliverySum' => $deliverySum,
            'totalSum' => $totalSum,
            'discountAmount' => $oldsum - $sum,
            'oldPricesSaleSum' => ($oldsum > 0) ? round((1 - $sum/$oldsum)*100, 2) : 0
        ];
    }

    private function calculatePromocodesDiscount(array $cartData): float
    {
        $discount = 0;

        if (isset($cartData['cart']['totals']['discount_only_promos'])) {
            $discount = (float) $cartData['cart']['totals']['discount_only_promos'];
            return $discount;
        }

        if (isset($cartData['cart']['products']) && is_array($cartData['cart']['products'])) {
            foreach ($cartData['cart']['products'] as $product) {
                if (isset($product['product_totals']['total_discount_only_promos'])) {
                    $discount += (float) $product['product_totals']['total_discount_only_promos'];
                }
            }
            if ($discount > 0) {
                return $discount;
            }
        }

        $fallbackPaths = [
            'cart.totals.promocode_discount',
            'cart.totals.promo_discount',
            'cart.promocode_discount',
            'totals.discount_only_promos',
            'totals.promocode_discount',
            'promocode_discount'
        ];

        foreach ($fallbackPaths as $path) {
            $pathParts = explode('.', $path);
            $value = $cartData;

            foreach ($pathParts as $part) {
                if (isset($value[$part])) {
                    $value = $value[$part];
                } else {
                    $value = null;
                    break;
                }
            }

            if (is_numeric($value) && $value > 0) {
                $discount = (float) $value;
                break;
            }
        }

        return $discount;
    }

    private function calculateDeliveryPrice(array $orderArray, float $discountedSum): float
    {
        $delivery_method = $orderArray['delivery'];

        if ($delivery_method !== 'delivery' || empty($orderArray['delivery_zone'])) {
            return 0;
        }

        $deliveryZone = $orderArray['delivery_zone'];

        switch ($deliveryZone) {
            case 'yellow':
                return 8;
            case 'green':
                // Для зеленой зоны проверяем сумму ПОСЛЕ применения промокода
                return ($discountedSum >= 40) ? 0 : 8;
            default:
                return 0;
        }
    }

    private function createOrder(array $orderArray, array $calculations, array $orderProducts = []): array
    {
        $fields = $this->buildOrderFields($orderArray, $calculations, $orderProducts);

        $order = new EvoCommerceOrders();
        $order->customer_id = auth()->user()->id;
        $order->name = $orderArray['first_name'] . ' ' . $orderArray['last_name'];
        $order->phone = $orderArray['phone'];
        $order->email = $orderArray['email'] ?? '';
        $order->hash = $this->generateUniqueHash();
        $order->status_id = 1;
        $order->fields = $fields;
        $order->lang = 'russian-UTF8';
        $order->currency = 'BYN';
        $order->amount = $calculations['totalSum'];
        $order->save();

        // Как на сайте: в БД храним минское wall-clock время (не UTC Laravel).
        $minskNow = now('Europe/Minsk')->format('Y-m-d H:i:s');
        DB::table('evo_commerce_orders')
            ->where('id', $order->id)
            ->update([
                'created_at' => $minskNow,
                'updated_at' => $minskNow,
            ]);

        return [
            'id' => $order->id,
            'created_at' => $minskNow,
        ];
    }

    private function saveOrderProducts(int $orderId, array $orderProducts): void
    {
        // pharmacy_id — generated column из JSON options.pharmacy_id
        $productsToInsert = collect($orderProducts)->map(function ($product) use ($orderId) {
            return [
                'order_id' => $orderId,
                'product_id' => $product['product_id'],
                'title' => $product['title'],
                'price' => $product['price'],
                'count' => $product['count'],
                'options' => $product['options'],
                'meta' => $product['meta'],
                'position' => $product['position'],
            ];
        })->all();

        if (!empty($productsToInsert)) {
            // Используем массовую вставку для производительности
            EvoCommerceOrderProducts::insert($productsToInsert);
        }
    }

    private function clearCartProducts(array $productIds): void
    {
        if (empty($productIds)) {
            return;
        }

        $cartId = $this->CartService->findCanonicalCart((int) auth()->id())->id;
        $this->CartService->modifyLockedCart($cartId, function (Cart $lockedCart) use ($productIds) {
            $lockedCart->products()->detach($productIds);
        });
    }


    private function clearCartProductsV2(array $products): void
    {
        if (empty($products)) {
            return;
        }

        $cartId = $this->CartService->findCanonicalCart((int) auth()->id())->id;
        $this->CartService->modifyLockedCart($cartId, function (Cart $lockedCart) use ($products) {
            $productIds = [];
            foreach ($products as $product) {
                if ($product['count'] == $product['requested_quantity']) {
                    $productIds[] = $product['product_id'];
                } else {
                    $lockedCart->products()->syncWithoutDetaching([
                        $product['product_id'] => ['quantity' => $product['requested_quantity'] - $product['count']],
                    ]);
                }
            }

            if (!empty($productIds)) {
                $lockedCart->products()->detach($productIds);
            }
        });
    }

    private function createOrderHistory(int $orderId): void
    {
        $history = new EvoCommerceOrderHistory();
        $history->order_id = $orderId;
        $history->status_id = 1;
        $history->comment = '';
        $history->notify = 0;
        $history->user_id = auth()->user()->id;
        $history->created_at = now();
        $history->save();
    }

    private function processOrderPayment(int $orderId, float $totalSum, string $paymentMethod): ?object
    {
        $payment = new EvoCommerceOrderPayments();
        $payment->order_id = $orderId;
        $payment->amount = $totalSum;
        $payment->hash = $this->generateUniqueHash();
        $payment->payment_method = $paymentMethod;
        $payment->meta = '{}';
        $payment->save();

        // Обработка платежей
        return match($paymentMethod) {
            'bepaid' => new Bepaid(),
            'oplati' => new Oplati(),
            'erip' => new EripExpresspay(),
            default => null
        };
    }

    public function createPaymentProcess(array $order) {
        $statusId = (int) ($order['status_id'] ?? 0);
        $paymentMethod = $order['payment_method']
            ?? data_get($order, 'fields.payment.id')
            ?? data_get($order, 'fields.payment_method');
        $isPaid = $order['is_paid'] ?? null;
        $totalSum = round((float) ($order['total_sum'] ?? $order['amount'] ?? 0), 2);
        $orderId = (int) ($order['order_id'] ?? $order['id'] ?? 0);

        if ($orderId <= 0) {
            return null;
        }

        // Оплата доступна после подтверждения оператором («Зарезервирован»).
        // status_id=10 оставляем для обратной совместимости.
        $isPayableStatus = in_array($statusId, [
            self::RESERVED_STATUS,
            self::AWAITING_PAY_STATUS,
        ], true);

        if (
            !$isPayableStatus ||
            empty($paymentMethod) ||
            $paymentMethod === 'cash' ||
            $isPaid === true ||
            $isPaid === 1 ||
            $isPaid === '1'
        ) {
            return null;
        }

        $existingPayment = $this->EvoCommerceOrderPayments->query()
            ->where('order_id', $orderId)
            ->where(function ($query) {
                $query->whereNull('paid')->orWhere('paid', 0);
            })
            ->orderByDesc('id')
            ->first();

        if ($existingPayment) {
            return match ($paymentMethod) {
                'bepaid' => new Bepaid(),
                'oplati' => new Oplati(),
                'erip' => new EripExpresspay(),
                default => null
            };
        }

        return $this->processOrderPayment($orderId, $totalSum, $paymentMethod);
    }

    private function updateOrderStatus(int $orderId, int $statusId): void
    {
        $order = EvoCommerceOrders::find($orderId);
        if ($order) {
            $order->status_id = $statusId;
            $order->save();
        }
    }

    private function formatOrderResponse(
        int $orderId,
        array $orderArray,
        array $calculations,
        array $orderProducts = [],
        ?string $createdAtMinsk = null,
    ): array {
        // Получаем информацию об аптеке
        $pharmacyData = $this->PharmacyService->getPharmacyById($orderArray['pharmacy_id']);
        $pharmacy = $this->extractPharmacyInfo($pharmacyData);

        // Полный адрес доставки
        $fullDeliveryAddress = $this->buildFullDeliveryAddress($orderArray);

        $delivery_method = $orderArray['delivery'];
        $isDelivery = $delivery_method === 'delivery';
        $delivery_method_title = $isDelivery ? "Доставка" : "Самовывоз";
        $payment_method_title = match($orderArray['payment']) {
            'cash' => "При получении",
            'bepaid' => "Bepaid (Банковская карта)",
            'oplati' => "Oplati",
            'erip' => "ЕРИП",
            default => $orderArray['payment']
        };

        $orderData = (object)[
            'order_id' => $orderId,
            'customer_id' => auth()->user()->id,
            'name' => $orderArray['first_name'] . ' ' . $orderArray['last_name'],
            'phone' => $orderArray['phone'],
            'email' => $orderArray['email'] ?? '',
            'status_title' => 'Новый',
            'created_at' => $createdAtMinsk
                ?? DB::table('evo_commerce_orders')
                    ->where('id', $orderId)
                    ->value('created_at')
                ?? now('Europe/Minsk')->format('Y-m-d H:i:s'),
            'pharmacy_name' => $pharmacy?->pagetitle ?? ($isDelivery ? 'Доставка' : 'Аптека'),
            'pharmacy_id' => $pharmacy?->pharmacy_id ?? $orderArray['pharmacy_id'],
            'address' => $pharmacy?->address ?? ($isDelivery ? ($fullDeliveryAddress ?? '') : ''),
            'prices_sum' => round($calculations['sum'], 2),
            'old_prices_sum' => round($calculations['oldsum'], 2),
            'old_prices_sale_sum' => round($calculations['oldPricesSaleSum'],2),
            'delivery_sum' => $calculations['deliverySum'],
            'total_sum' => round($calculations['totalSum'], 2),
            'promocodes_discount' => $calculations['promocodesDiscount'],
            'promocodes' => $orderArray['promocodes'] ?? [],
            'comment' => $orderArray['comment'] ?? '',
            'delivery_method' => $delivery_method,
            'delivery_method_title' => $delivery_method_title,
            'full_delivery_address' => $fullDeliveryAddress,
            'delivery_entrance' => $orderArray['entrance'] ?? null,
            'delivery_floor' => $orderArray['floor'] ?? null,
            'delivery_apartment' => $orderArray['apartment'] ?? null,
            'delivery_intercom' => $orderArray['intercom'] ?? null,
            'delivery_comment' => $orderArray['comment'] ?? null,
            'payment_method' => $orderArray['payment'],
            'payment_method_title' => $payment_method_title,
            'has_discount' => ($calculations['oldsum'] > $calculations['sum']),
            'discount_amount' => $calculations['discountAmount'],
            'is_delivery' => ($calculations['deliverySum'] > 0),
            'has_promocodes' => ($calculations['promocodesDiscount'] > 0),
            'order_products_json' => $orderProducts,
        ];

        return [
            'order' => $orderData,
            'summary' => [
                'products_price' => $orderData->prices_sum,
                'products_price_old' => $orderData->old_prices_sum,
                'discount_percent' => $orderData->old_prices_sale_sum,
                'discount_amount' => $orderData->discount_amount,
                'promocodes_discount' => $orderData->promocodes_discount,
                'delivery_price' => $orderData->delivery_sum,
                'total_price' => $orderData->total_sum,
            ],
            'delivery_info' => [
                'method' => $orderData->delivery_method,
                'method_title' => $orderData->delivery_method_title,
                'address' => $orderData->full_delivery_address,
                'is_delivery' => $orderData->is_delivery,
                'entrance' => $orderData->delivery_entrance,
                'floor' => $orderData->delivery_floor,
                'apartment' => $orderData->delivery_apartment,
                'intercom' => $orderData->delivery_intercom,
                'comment' => $orderData->delivery_comment,
            ],
            'payment_info' => [
                'method' => $orderData->payment_method,
                'method_title' => $orderData->payment_method_title,
            ],
            'additional' => [
                'comment' => $orderData->comment,
                'has_discount' => $orderData->has_discount,
                'has_promocodes' => $orderData->has_promocodes,
                'promocodes' => $orderData->promocodes,
                'payment_link' => null
            ]
        ];
    }

    private function extractPharmacyInfo($pharmacyData): ?object
    {
        if (is_array($pharmacyData) && !empty($pharmacyData)) {
            return (object)$pharmacyData[0];
        } elseif (is_object($pharmacyData) && method_exists($pharmacyData, 'first')) {
            return $pharmacyData->first();
        } elseif (is_object($pharmacyData)) {
            return $pharmacyData;
        }
        return null;
    }

    private function buildFullDeliveryAddress(array $orderArray): ?string
    {
        if ($orderArray['delivery'] !== 'delivery') {
            return null;
        }

        $addressParts = [];
        if (!empty($orderArray['city'])) $addressParts[] = $orderArray['city'];
        if (!empty($orderArray['address'])) $addressParts[] = $orderArray['address'];
        if (!empty($orderArray['entrance'])) $addressParts[] = 'подъезд ' . $orderArray['entrance'];
        if (!empty($orderArray['floor'])) $addressParts[] = 'этаж ' . $orderArray['floor'];
        if (!empty($orderArray['apartment'])) $addressParts[] = 'кв. ' . $orderArray['apartment'];
        if (!empty($orderArray['intercom'])) $addressParts[] = 'домофон ' . $orderArray['intercom'];

        return !empty($addressParts) ? implode(', ', $addressParts) : null;
    }

    private function getProductsInfo(array $productIds): Collection
    {
        $uncachedIds = array_diff($productIds, array_keys($this->productCache));

        if (!empty($uncachedIds)) {
            $products = $this->ProductInfoViewJson
                ->query()
                ->select(['product_id', 'product_charachters', 'promocodes_json'])
                ->whereIn('product_id', $uncachedIds)
                ->get();

            foreach ($products as $product) {
                $this->productCache[$product->product_id] = $product;
            }
        }

        return collect($productIds)
            ->map(fn($id) => $this->productCache[$id] ?? null)
            ->filter()
            ->keyBy('product_id');
    }

    /**
     * Безопасное декодирование JSON с проверкой типа данных
     */
    private function safeJsonDecode($data): ?array
    {
        if (is_null($data)) {
            return null;
        }

        if (is_array($data)) {
            return $data;
        }

        if (!is_string($data)) {
            Log::warning('Unexpected data type for JSON decode', [
                'type' => gettype($data),
                'value' => $data
            ]);
            return null;
        }

        $decoded = json_decode($data, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            Log::warning('JSON decode error', [
                'error' => json_last_error_msg(),
                'data' => $data
            ]);
            return null;
        }

        return $decoded;
    }

    public function getDetailed(string $userId, int $orderId): Collection
    {
        $orders = $this->OrderViewJson->query()
            ->select('*') // Явно выбираем все поля включая order_products_json
            ->where('customer_id', $userId)
            ->where('id', $orderId)
            ->get();

        if ($orders->isEmpty()) {
            return $orders;
        }

        return $this->enrichOrdersWithProductInfo($orders);
    }

    private function enrichOrdersWithProductInfo(Collection $orders): Collection
    {
        if ($orders->isEmpty()) {
            return $orders;
        }

        $orderIds = $orders->pluck('id')->toArray();
        $orderProductsByOrderId = $this->EvoCommerceOrderProducts->query()
            ->whereIn('order_id', $orderIds)
            ->get()
            ->groupBy('order_id');

        // N+1 Fix: Собираем все ID аптек из всех заказов
        $pharmacyIds = collect($orderProductsByOrderId)->flatten()->map(function ($product) {
            $options = $this->safeJsonDecode($product->options) ?? [];
            return $options['pickup_pharmacy_id'] ?? $options['pharmacy_id'] ?? null;
        })->filter();

        foreach ($orders as $order) {
            $orderFields = $this->safeJsonDecode($order->fields) ?? [];
            $pickupPharmacyId = $this->resolveOrderPickupPharmacyId($orderFields);
            if ($pickupPharmacyId) {
                $pharmacyIds->push($pickupPharmacyId);
            }
        }

        $pharmacyIds = $pharmacyIds->unique()->values()->toArray();

        // N+1 Fix: Загружаем информацию по всем аптекам одним запросом
        $pharmaciesById = $this->getPharmaciesInfo($pharmacyIds);

        $productIds = collect($orderProductsByOrderId)
            ->flatten()
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $productsFullInfo = $this->getProductsInfo($productIds);

        return $orders->transform(function($order) use ($orderProductsByOrderId, $pharmaciesById, $productsFullInfo) {
            $products = $orderProductsByOrderId->get($order->id, collect());

            $order->order_products_json = $products->map(function($product) use ($productsFullInfo) {
                $options = $this->safeJsonDecode($product->options) ?? [];
                $item = [
                    'product_id' => $product->product_id,
                    'pharmacy_id' => $options['pharmacy_id'] ?? null,
                    'product_title' => $product->title,
                    'price' => (float) round($product->price, 2),
                    'position' => $product->position,
                    'count' => $product->count,
                    'options' => $options,
                ];

                return $this->enrichProductWithFullInfo($item, $productsFullInfo);
            })->toArray();

            $orderFields = $this->safeJsonDecode($order->fields) ?? [];

            $displayPharmacyId = $this->resolveOrderDisplayPharmacyId(
                $orderFields,
                $order->order_products_json,
            );

            // N+1 Fix: Получаем аптеку из заранее загруженной коллекции
            $pharmacy = $displayPharmacyId
                ? ($pharmaciesById->get($displayPharmacyId) ?? $this->getPharmacyInfo($displayPharmacyId))
                : null;

            return $this->transformOrderWithEnrichedData($order, $pharmacy, $orderFields, $order->order_products_json);
        });
    }

    private function enrichProductWithFullInfo(array $product, Collection $productsFullInfo): array
    {
        $options = is_array($product['options'] ?? null) ? $product['options'] : [];

        $fullInfo = $productsFullInfo->get($product['product_id']);
        if ($fullInfo) {
            $productCharachters = $this->safeJsonDecode($fullInfo->product_charachters);
            $productPromocodes = $this->safeJsonDecode($fullInfo->promocodes_json);

            $product['image'] = $productCharachters['image'] ?? null;
            $product['promocodes'] = $productPromocodes ?? [];
            $product['product_info'] = $productCharachters;
        }

        if (empty($product['image']) && !empty($options['image'])) {
            $product['image'] = $options['image'];
        }

        return $product;
    }

    private function resolvePickupPharmacyIdFromProducts(array $enrichedProducts): ?int
    {
        foreach ($enrichedProducts as $product) {
            $options = is_array($product['options'] ?? null) ? $product['options'] : [];
            $pickupId = (int) ($options['pickup_pharmacy_id'] ?? 0);
            if ($pickupId > 0 && $pickupId !== PharmaciesView::PHARMACY_ID_FOR_DELIVERY) {
                return $pickupId;
            }
        }

        return null;
    }

    private function resolveOrderPickupPharmacyId(array $orderFields): ?int
    {
        $pharmacyId = (int) ($orderFields['pharmacy_id'] ?? 0);

        if ($pharmacyId > 0 && $pharmacyId !== PharmaciesView::PHARMACY_ID_FOR_DELIVERY) {
            return $pharmacyId;
        }

        return null;
    }

    private function isDeliveryOrderFields(array $orderFields): bool
    {
        $deliveryId = $orderFields['delivery']['id'] ?? $orderFields['delivery_method'] ?? null;

        return in_array($deliveryId, ['delivery', 'green', 'yellow', 'red'], true);
    }

    /**
     * Аптека для отображения в истории заказов.
     * Для самовывоза — выбранная пользователем точка, не склад из options товара.
     */
    private function resolveOrderDisplayPharmacyId(array $orderFields, array $enrichedProducts): ?int
    {
        if ($this->isDeliveryOrderFields($orderFields)) {
            return null;
        }

        $fromFields = $this->resolveOrderPickupPharmacyId($orderFields);
        if ($fromFields) {
            return $fromFields;
        }

        $fromProducts = $this->resolvePickupPharmacyIdFromProducts($enrichedProducts);
        if ($fromProducts) {
            return $fromProducts;
        }

        if ($this->isMobileOrder($orderFields)) {
            return null;
        }

        // Сайт: в options товара лежит аптека самовывоза.
        return collect($enrichedProducts)
            ->pluck('pharmacy_id')
            ->filter()
            ->first();
    }

    private function getPharmacyInfo(?int $pharmacyId): ?object
    {
        if (!$pharmacyId) {
            return null;
        }

        try {
            return DB::table('evo_pharmacies_view')
                ->where('pharmacy_id', $pharmacyId)
                ->first();
        } catch (\Exception $e) {
            Log::warning('Pharmacy info not available', ['pharmacy_id' => $pharmacyId]);
            return null;
        }
    }

    /**
     * N+1 Fix: Загружает информацию по нескольким аптекам одним запросом.
     */
    private function getPharmaciesInfo(array $pharmacyIds): Collection
    {
        if (empty($pharmacyIds)) {
            return collect();
        }

        $key = 'pharmacies:' . md5(json_encode(array_values(array_unique($pharmacyIds))));
        return Cache::remember($key, 1600, function() use ($pharmacyIds) {
            try {
                return DB::table('evo_pharmacies_view')
                    ->whereIn('pharmacy_id', $pharmacyIds)
                    ->get()
                    ->keyBy('pharmacy_id');
            } catch (\Exception $e) {
                Log::warning('Не получили информацию: ', ['pharmacy_ids' => $pharmacyIds]);
                return collect();
            }
        });
    }

    private function transformOrderWithEnrichedData($order, ?object $pharmacy, array $orderFields, array $enrichedProducts): object
    {
        $order->order_products_json = $enrichedProducts;
        $this->applyOrderPharmacyDisplay($order, $pharmacy, $orderFields, $enrichedProducts);

        if (isset($order->created_at)) {
            $order->created_at = $this->formatOrderDateTimeForApi($order->created_at, $orderFields);
        }
        if (isset($order->updated_at)) {
            $order->updated_at = $this->formatOrderDateTimeForApi($order->updated_at, $orderFields);
        }

        if (!empty($orderFields)) {
            $this->fillOrderFieldsFromJson($order, $orderFields);
        }

        return $order;
    }

    private function applyOrderPharmacyDisplay(
        $order,
        ?object $pharmacy,
        array $orderFields,
        array $enrichedProducts,
    ): void {
        if ($this->isDeliveryOrderFields($orderFields)) {
            return;
        }

        $pickupPharmacyId = $this->resolveOrderDisplayPharmacyId($orderFields, $enrichedProducts);

        if ($pickupPharmacyId && (!$pharmacy || (int) ($pharmacy->pharmacy_id ?? 0) !== $pickupPharmacyId)) {
            $pharmacy = $this->getPharmacyInfo($pickupPharmacyId) ?? $pharmacy;
        }

        if (!empty($orderFields['pharmacy_name'])) {
            $order->pharmacy_name = (string) $orderFields['pharmacy_name'];
        } elseif ($pharmacy?->pagetitle) {
            $order->pharmacy_name = $pharmacy->pagetitle;
        } else {
            $order->pharmacy_name = $order->pharmacy_name ?? 'Аптека';
        }

        if (!empty($orderFields['pharmacy_address'])) {
            $order->address = (string) $orderFields['pharmacy_address'];
        } elseif ($pharmacy?->address) {
            $order->address = $pharmacy->address;
        }

        if ($pickupPharmacyId) {
            $order->pharmacy_id = $pickupPharmacyId;
        } elseif ($pharmacy?->pharmacy_id) {
            $order->pharmacy_id = $pharmacy->pharmacy_id;
        }
    }

    public function formatOrderDateTimeForApi($dateTime, ?array $orderFields = null): string
    {
        if (empty($dateTime)) {
            return '';
        }

        $storageTz = $this->resolveOrderDateTimeStorageTimezone($orderFields);

        if ($dateTime instanceof \Carbon\Carbon) {
            $carbon = $dateTime->copy()->timezone($storageTz);
        } else {
            $carbon = \Carbon\Carbon::parse((string) $dateTime, $storageTz);
        }

        return $carbon->setTimezone('Europe/Minsk')->format('Y-m-d H:i:s');
    }

    private function resolveOrderDateTimeStorageTimezone(?array $orderFields): string
    {
        if (($orderFields['time_storage'] ?? '') === 'minsk') {
            return 'Europe/Minsk';
        }

        if ($this->isMobileOrder($orderFields)) {
            return 'UTC';
        }

        return 'Europe/Minsk';
    }

    private function isMobileOrder(?array $orderFields): bool
    {
        if ($orderFields === null) {
            return false;
        }

        if (($orderFields['order_source'] ?? '') === 'mobile') {
            return true;
        }

        $items = $orderFields['orderData']['items'] ?? [];
        if (!is_array($items) || $items === []) {
            return false;
        }

        $first = $items[0] ?? [];

        return isset($first['productId']) && !isset($first['product']);
    }

    private function fillOrderFieldsFromJson($order, array $orderFields): void
    {
        $sumData = $orderFields['sum'] ?? [];

        $order->prices_sum = $sumData['pricesSum'] ?? $order->amount ?? 0;
        $order->old_prices_sum = $sumData['oldPricesSum'] ?? $order->amount ?? 0;
        $order->old_prices_sale_sum = $sumData['oldPricesSaleSum'] ?? 0;
        $order->delivery_sum = $sumData['deliverySum'] ?? 0;
        $order->total_sum = $sumData['totalSum'] ?? $order->amount ?? 0;
        $order->promocodes_discount = $sumData['promocodesDiscount'] ?? 0;

        if ($order->prices_sum == 0 && isset($order->order_products_json) && is_array($order->order_products_json)) {
            $calculatedSum = 0;
            foreach ($order->order_products_json as $product) {
                $calculatedSum += ($product['price'] ?? 0) * ($product['count'] ?? 1);
            }
            if ($calculatedSum > 0) {
                $order->prices_sum = $calculatedSum;
                $order->total_sum = $calculatedSum + $order->delivery_sum;
            }
        }

        $order->promocodes = $orderFields['promocodes'] ?? [];
        $order->comment = $orderFields['comment'] ?? '';

        // Информация о доставке
        if (!empty($orderFields['delivery'])) {
            $this->fillDeliveryInfo($order, $orderFields['delivery'], $orderFields);
        }

        // Информация о способе оплаты
        if (!empty($orderFields['payment'])) {
            $order->payment_method = $orderFields['payment']['id'] ?? $orderFields['payment_method'] ?? null;
            $order->payment_method_title = $orderFields['payment']['title'] ?? $orderFields['payment_method_title'] ?? null;
        }

        // Дополнительные поля
        $order->has_discount = ($order->old_prices_sum > $order->prices_sum);
        $order->discount_amount = $order->old_prices_sum - $order->prices_sum;
        $order->is_delivery = ($order->delivery_sum > 0);
        $order->has_promocodes = ($order->promocodes_discount > 0);
    }

    private function fillDeliveryInfo($order, array $deliveryInfo, array $orderFields): void
    {
        $order->delivery_method = $deliveryInfo['id'] ?? $orderFields['delivery_method'] ?? null;
        $order->delivery_method_title = $deliveryInfo['title'] ?? $orderFields['delivery_method_title'] ?? null;

        // Детализация адреса доставки
        $order->delivery_entrance = $deliveryInfo['entrance'] ?? $orderFields['entrance'] ?? null;
        $order->delivery_floor = $deliveryInfo['floor'] ?? $orderFields['floor'] ?? null;
        $order->delivery_apartment = $deliveryInfo['apartment'] ?? $orderFields['apartment'] ?? null;
        $order->delivery_intercom = $deliveryInfo['intercom'] ?? $orderFields['intercom'] ?? null;
        $order->delivery_comment = $orderFields['comment'] ?? null;

        // Полный адрес доставки
        $addressParts = [];
        if (!empty($deliveryInfo['city'])) $addressParts[] = $deliveryInfo['city'];
        if (!empty($deliveryInfo['street'])) $addressParts[] = $deliveryInfo['street'];
        if (!empty($deliveryInfo['entrance'])) $addressParts[] = 'подъезд ' . $deliveryInfo['entrance'];
        if (!empty($deliveryInfo['floor'])) $addressParts[] = 'этаж ' . $deliveryInfo['floor'];
        if (!empty($deliveryInfo['apartment'])) $addressParts[] = 'кв. ' . $deliveryInfo['apartment'];
        if (!empty($deliveryInfo['intercom'])) $addressParts[] = 'домофон ' . $deliveryInfo['intercom'];

        $order->full_delivery_address = !empty($addressParts) ? implode(', ', $addressParts) : null;
    }

    public function getList(string $userId, ?int $isActive, ?int $number, ?array $delivery): Collection
    {
        $deliveryTitles = $this->getDeliveryTitles($delivery);

        $orders = $this->EvoCommerceOrders->query()
            ->select([
                'id as order_id',
                'id',
                'customer_id',
                'created_at',
                'updated_at',
                'phone',
                'name',
                'email',
                'amount',
                'currency',
                'status_id',
                'fields'
            ])
            ->with(['status:id,title'])
            ->where('customer_id', $userId)
            ->when(!empty($number), fn($query) => $query->where('id', $number))
            ->when((!empty($isActive) && $isActive == 1), function($query) {
                $inactiveIds = $this->getInactiveStatusIds();
                if (!empty($inactiveIds)) {
                    $query->whereNotIn('status_id', $inactiveIds);
                }
            })
            ->orderBy('id', 'desc')
            ->get();

        if ($orders->isNotEmpty()) {
            return $this->enrichOrdersWithProductInfo($orders);
        }

        return $orders;
    }

    private function getDeliveryTitles(?array $delivery): array
    {
        if (empty($delivery)) {
            return array_merge(DELIVERY_TITLES, SELF_GET_TITLES);
        }

        $deliveryArCount = count($delivery);

        if ($deliveryArCount == 1 && $delivery[0] == 'Самовывоз') {
            return SELF_GET_TITLES;
        }

        if ($deliveryArCount == 2) {
            return array_merge(DELIVERY_TITLES, SELF_GET_TITLES);
        }

        return DELIVERY_TITLES;
    }

    public function getOrderStatuses(): Collection
    {
        return $this->EvoCommerceOrderStatuses->query()->get();
    }

    public function roundOrderFields(array $orderArray):array
    {
        if (isset($orderArray['amount']) ) {
            $orderArray['amount'] = round($orderArray['amount'],2);
        }
        if (isset($orderArray['sum_prices']) ) {
            $orderArray['sum_prices'] = round($orderArray['sum_prices'],2);
        }
        if (isset($orderArray['sum_prices_old']) ) {
            $orderArray['sum_prices_old'] = round($orderArray['sum_prices_old'],2);
        }
        if (isset($orderArray['total_sum']) ) {
            $orderArray['total_sum'] = round($orderArray['total_sum'],2);
        }
        return $orderArray;
    }

    private function getInactiveStatusIds(): array
    {
        return Cache::remember('inactive_status_ids', 600, function() {
            try {
                return $this->EvoCommerceOrderStatuses->query()
                    ->whereIn('title', INACTIVE_STATUSES)
                    ->pluck('id')
                    ->all();
            } catch (\Exception $e) {
                Log::warning('Не получили список неактивных статусов', ['error' => $e->getMessage()]);
                return [];
            }
        });
    }

    /**
     * Данные для обмена с 1С по одному товару.
     */
    private function resolveProductOneCMeta(int $productId, int $orderPharmacyId, bool $isDeliveryOrder): array
    {
        $deliveryPharmacyId = PharmaciesView::PHARMACY_ID_FOR_DELIVERY;

        $productUid1c = (string) DB::table('evo_site_tmplvar_contentvalues as tvc')
            ->join('evo_site_tmplvars as tv', 'tv.id', '=', 'tvc.tmplvarid')
            ->where('tv.name', 'product_uid_1c')
            ->where('tvc.contentid', $productId)
            ->value('tvc.value');

        $pharmacyId = $orderPharmacyId;
        if ($isDeliveryOrder || $orderPharmacyId === $deliveryPharmacyId) {
            // Для доставки в 1С всегда используем виртуальную аптеку доставки (uid_1c = 64).
            $pharmacyId = $deliveryPharmacyId;
        }
        // Самовывоз: как на сайте — выбранная аптека, не склад с max остатком.

        if ($pharmacyId <= 0) {
            return [
                'product_uid_1c' => $productUid1c,
                'pharmacy_id' => 0,
                'pharmacy_uid' => 0,
                'offer' => null,
            ];
        }

        $pharmacyUid = (int) DB::table('evo_site_tmplvar_contentvalues as tvc')
            ->join('evo_site_tmplvars as tv', 'tv.id', '=', 'tvc.tmplvarid')
            ->where('tv.name', 'ID_punkt')
            ->where('tvc.contentid', $pharmacyId)
            ->value('tvc.value');

        $offer = DB::table('evo_offers')
            ->where('product_id', $productId)
            ->where('pharmacy_id', $pharmacyId)
            ->where('price', '>', 0)
            ->orderByRaw('CAST(COALESCE(NULLIF(TRIM(stock_count), ""), "0") AS DECIMAL(12,3)) DESC')
            ->first(['id', 'product_id', 'pharmacy_id', 'uid', 'expiration_date', 'price']);

        if ($productUid1c === '' && $offer && !empty($offer->uid) && $pharmacyUid > 0) {
            $productUid1c = $this->extractProductUidFromOfferUid((string) $offer->uid, $pharmacyUid);
        }

        return [
            'product_uid_1c' => $productUid1c,
            'pharmacy_id' => $pharmacyId,
            'pharmacy_uid' => $pharmacyUid,
            'offer' => $offer,
        ];
    }

    private function extractProductUidFromOfferUid(string $offerUid, int $pharmacyUid): string
    {
        $suffix = '-' . $pharmacyUid;
        if ($pharmacyUid > 0 && str_ends_with($offerUid, $suffix)) {
            return substr($offerUid, 0, -strlen($suffix));
        }

        return '';
    }

    private function buildDeliveryOrderProduct(float $deliveryPrice, int $position, int $deliveryPharmacyId): array
    {
        $oneCMeta = $this->resolveProductOneCMeta(
            self::DELIVERY_PRODUCT_ID,
            $deliveryPharmacyId,
            false,
        );

        $offerId = (int) ($oneCMeta['offer']?->id ?? 0);
        $price = round($deliveryPrice, 2);

        return [
            'product_id' => self::DELIVERY_PRODUCT_ID,
            'title' => 'Доставка',
            'price' => $price,
            'count' => 1,
            'requested_quantity' => 1,
            'options' => json_encode([
                'id' => $offerId,
                'id_1c' => $oneCMeta['product_uid_1c'],
                'pharmacy_uid_1c' => $oneCMeta['pharmacy_uid'],
                'offer_id' => $offerId,
                'pharmacy_id' => $deliveryPharmacyId,
                'product_id' => self::DELIVERY_PRODUCT_ID,
                'iscancellations' => false,
                'number_1c' => 0,
                'price' => $price,
                'price_old' => $price,
                'expiration_date' => null,
                'image' => null,
                'promocodes' => [],
            ], JSON_UNESCAPED_UNICODE),
            'meta' => json_encode([], JSON_UNESCAPED_UNICODE),
            'position' => $position,
            'image' => null,
            'promocodes' => [],
            'product_info' => null,
        ];
    }

    private function resolveDeliveryId(array $orderArray): string
    {
        if (($orderArray['delivery'] ?? '') !== 'delivery') {
            return 'self';
        }

        return match ($orderArray['delivery_zone'] ?? '') {
            'green' => 'green',
            'yellow' => 'yellow',
            default => 'delivery',
        };
    }

    private function resolveDeliveryTitle(string $deliveryId): string
    {
        return match ($deliveryId) {
            'self' => 'Самовывоз',
            'green' => 'Зелёная зона доставки',
            'yellow' => 'Жёлтая зона доставки',
            default => 'Доставка',
        };
    }

    private function resolvePaymentTitle(string $paymentMethod): string
    {
        return match ($paymentMethod) {
            'cash' => 'При получении',
            'bepaid' => 'Bepaid (Банковская карта)',
            'oplati' => 'Oplati',
            'erip' => 'ЕРИП',
            default => $paymentMethod,
        };
    }

    private function resolvePaymentInfo(string $paymentMethod): array
    {
        $payments = $this->getCartPaymentsConfig();
        $payment = collect($payments)->firstWhere('id', $paymentMethod);

        if ($payment) {
            return [
                'payment_code' => (int) ($payment['payment_code'] ?? 0),
                'online' => ($payment['online'] ?? false) === true || ($payment['online'] ?? '') === 'yes',
            ];
        }

        return [
            'payment_code' => match ($paymentMethod) {
                'cash' => 0,
                'bepaid' => 1,
                'erip' => 2,
                'oplati' => 3,
                default => 0,
            },
            'online' => in_array($paymentMethod, ['bepaid', 'oplati', 'erip'], true),
        ];
    }

    private function getCartPaymentsConfig(): array
    {
        return Cache::remember('site_cart_payments', 3600, function () {
            try {
                $raw = EvoSystemSetting::query()
                    ->where('setting_name', 'site_cart_payments')
                    ->value('setting_value');

                if (empty($raw)) {
                    return [];
                }

                $values = json_decode((string) $raw, true);
                if (!is_array($values)) {
                    return [];
                }

                $payments = [];
                foreach ($values as $value) {
                    if (($value['type'] ?? '') !== 'row' || empty($value['items'])) {
                        continue;
                    }

                    $item = [];
                    foreach ($value['items'] as $fieldKey => $field) {
                        $item[$fieldKey] = $field['value'] ?? null;
                    }

                    $item['online'] = ($item['online'] ?? 'no') === 'yes';
                    $payments[] = $item;
                }

                return $payments;
            } catch (\Exception $e) {
                Log::warning('Не удалось загрузить site_cart_payments', ['error' => $e->getMessage()]);

                return [];
            }
        });
    }

    private function buildOrderDataItems(array $orderProducts): array
    {
        $items = [];

        foreach ($orderProducts as $product) {
            $options = $this->safeJsonDecode($product['options'] ?? null) ?? [];

            $items[] = [
                'id' => ($options['id_1c'] ?? '') . '-' . ($options['pharmacy_uid_1c'] ?? 0),
                'productId' => (int) ($product['product_id'] ?? 0),
                'offerId' => (int) ($options['offer_id'] ?? $options['id'] ?? 0),
                'count' => (int) ($product['count'] ?? 0),
                'price' => round((float) ($product['price'] ?? 0), 2),
            ];
        }

        return $items;
    }

    private function buildOrderFields(array $orderArray, array $calculations, array $orderProducts): string
    {
        $deliveryId = $this->resolveDeliveryId($orderArray);
        $deliveryTitle = $this->resolveDeliveryTitle($deliveryId);
        $paymentMethod = (string) $orderArray['payment'];
        $paymentTitle = $this->resolvePaymentTitle($paymentMethod);
        $paymentInfo = $this->resolvePaymentInfo($paymentMethod);

        $pickupPharmacyId = null;
        $pickupPharmacyName = null;
        $pickupPharmacyAddress = null;
        if ($deliveryId === 'self') {
            $pharmacyId = (int) ($orderArray['pharmacy_id'] ?? 0);
            if ($pharmacyId > 0 && $pharmacyId !== PharmaciesView::PHARMACY_ID_FOR_DELIVERY) {
                $pickupPharmacyId = $pharmacyId;
                $pickupPharmacy = $this->extractPharmacyInfo(
                    $this->PharmacyService->getPharmacyById($pickupPharmacyId),
                );
                $pickupPharmacyName = $pickupPharmacy?->pagetitle;
                $pickupPharmacyAddress = $pickupPharmacy?->address;
            }
        }

        $sum = [
            'pricesSum' => $calculations['sum'],
            'oldPricesSum' => $calculations['oldsum'],
            'oldPricesSaleSum' => $calculations['oldPricesSaleSum'],
            'promocodesDiscount' => $calculations['promocodesDiscount'],
            'deliverySum' => $calculations['deliverySum'],
            'totalSum' => $calculations['totalSum'],
            'delivery' => $calculations['deliverySum'],
            'total' => $calculations['totalSum'],
        ];

        $delivery = [
            'id' => $deliveryId,
            'title' => $deliveryTitle,
            'city' => $orderArray['city'] ?? '',
            'street' => $orderArray['address'] ?? '',
            'house' => '',
            'entrance' => $orderArray['entrance'] ?? '',
            'floor' => $orderArray['floor'] ?? '',
            'apartment' => $orderArray['apartment'] ?? '',
            'intercom' => $orderArray['intercom'] ?? '',
            'deliveryComment' => $orderArray['comment'] ?? '',
            'price' => $calculations['deliverySum'],
        ];

        $payment = [
            'id' => $paymentMethod,
            'title' => $paymentTitle,
            'caption' => '',
            'payment_code' => $paymentInfo['payment_code'],
            'online' => $paymentInfo['online'],
        ];

        $contact = [
            'name' => trim(($orderArray['first_name'] ?? '') . ' ' . ($orderArray['last_name'] ?? '')),
            'phone' => $orderArray['phone'] ?? '',
            'email' => $orderArray['email'] ?? '',
            'comment' => $orderArray['comment'] ?? '',
        ];

        $orderData = [
            'items' => $this->buildOrderDataItems($orderProducts),
            'delivery' => $delivery,
            'payment' => $payment,
            'contact' => $contact,
            'sum' => $sum,
            'promocodes' => $orderArray['promocodes'] ?? [],
            'from1C' => false,
            'payment_code' => $paymentInfo['payment_code'],
        ];

        return json_encode([
            'comment' => $orderArray['comment'] ?? '',
            'agree' => true,
            'city' => $orderArray['city'] ?? '',
            'street' => $orderArray['address'] ?? '',
            'entrance' => $orderArray['entrance'] ?? '',
            'floor' => $orderArray['floor'] ?? '',
            'apartment' => $orderArray['apartment'] ?? '',
            'intercom' => $orderArray['intercom'] ?? '',
            'pharmacy_id' => $pickupPharmacyId,
            'pharmacy_name' => $pickupPharmacyName,
            'pharmacy_address' => $pickupPharmacyAddress,
            'delivery' => $delivery,
            'payment' => $payment,
            'promocodes' => $orderArray['promocodes'] ?? [],
            'sum' => $sum,
            'delivery_method' => $deliveryId,
            'delivery_method_title' => $deliveryTitle,
            'payment_method' => $paymentMethod,
            'payment_method_title' => $paymentTitle,
            'payment_code' => $paymentInfo['payment_code'],
            'is_paid' => false,
            'online_payment_price' => 0,
            'order_source' => 'mobile',
            'time_storage' => 'minsk',
            'orderData' => $orderData,
        ], JSON_UNESCAPED_UNICODE);
    }
}
