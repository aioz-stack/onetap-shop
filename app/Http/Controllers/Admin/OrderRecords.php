<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AssignmentStatus;
use App\Enums\AssignmentType;
use App\Enums\CollectionStatus;
use App\Enums\SellerOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\DeliveryAssignment;
use App\Models\LogisticsPartner;
use App\Models\RiderProfile;
use App\Models\SellerOrder;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transaction records: one row per seller order with its money split (product price, rider fee,
 * COD collected, admin fee, seller net), who moved it, and where its cash is.
 */
class OrderRecords extends Controller
{
    private const REMITTANCE_FILTERS = ['not_collected', 'collected', 'remitted', 'remitted_to_admin', 'discrepancy', 'prepaid'];

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search')),
            'from' => $request->date('from')?->toDateString(),
            'to' => $request->date('to')?->toDateString(),
            'shop' => $request->integer('shop') ?: null,
            'rider' => $request->integer('rider') ?: null,
            'partner' => $request->integer('partner') ?: null,
            'status' => SellerOrderStatus::tryFrom((string) $request->query('status'))?->value,
            'remittance' => in_array($request->query('remittance'), self::REMITTANCE_FILTERS, true) ? $request->query('remittance') : null,
        ];

        $orders = $this->query($filters)
            ->with([
                'order:id,order_number,user_id,placed_at', 'order.customer:id,name', 'shop:id,name',
                'shipment.logisticsPartner:id,name', 'shipment.collection', 'shipment.proof.rider.user:id,name',
                'shipment.assignments' => fn ($query) => $query->whereNotIn('status', [AssignmentStatus::Cancelled, AssignmentStatus::Declined])->with('rider.user:id,name')->orderBy('id'),
            ])
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SellerOrder $order) => $this->row($order));

        return Inertia::render('Admin/Finance/OrderRecords', [
            'orders' => $orders,
            'filters' => $filters,
            'options' => [
                'shops' => Shop::query()->orderBy('name')->get(['id', 'name'])->map(fn ($shop) => ['value' => (string) $shop->id, 'label' => $shop->name]),
                'riders' => RiderProfile::query()->with('user:id,name')->get()->map(fn ($rider) => ['value' => (string) $rider->id, 'label' => $rider->user?->name])->sortBy('label')->values(),
                'partners' => LogisticsPartner::query()->orderBy('name')->get(['id', 'name'])->map(fn ($partner) => ['value' => (string) $partner->id, 'label' => $partner->name]),
                'statuses' => SellerOrderStatus::options(),
                'remittance' => collect(self::REMITTANCE_FILTERS)->map(fn ($value) => ['value' => $value, 'label' => CollectionStatus::tryFrom($value)?->label() ?? Str::headline($value)]),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<SellerOrder>
     */
    private function query(array $filters): Builder
    {
        return SellerOrder::query()
            ->when($filters['search'] !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('reference', 'like', "%{$filters['search']}%")
                ->orWhereHas('order', fn ($orders) => $orders->where('order_number', 'like', "%{$filters['search']}%"))
                ->orWhereHas('shipment', fn ($shipments) => $shipments->where('tracking_number', 'like', "%{$filters['search']}%"))))
            ->when($filters['from'], fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'], fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->when($filters['shop'], fn ($query, $shop) => $query->where('shop_id', $shop))
            ->when($filters['status'], fn ($query, $status) => $query->where('status', $status))
            ->when($filters['partner'], fn ($query, $partner) => $query->whereHas('shipment', fn ($shipments) => $shipments->where('logistics_partner_id', $partner)->orWhere('pickup_partner_id', $partner)))
            ->when($filters['rider'], fn ($query, $rider) => $query->whereHas('shipment.assignments', fn ($assignments) => $assignments->where('rider_profile_id', $rider)->whereNotIn('status', [AssignmentStatus::Cancelled, AssignmentStatus::Declined])))
            ->when($filters['remittance'], fn ($query, $remittance) => match ($remittance) {
                'prepaid' => $query->whereHas('shipment', fn ($shipments) => $shipments->where('cod_amount', 0)),
                'not_collected' => $query->whereDoesntHave('shipment.collection')->where(fn ($inner) => $inner->whereDoesntHave('shipment')->orWhereHas('shipment', fn ($shipments) => $shipments->where('cod_amount', '>', 0))),
                default => $query->whereHas('shipment.collection', fn ($collections) => $collections->where('status', $remittance)),
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SellerOrder $order): array
    {
        $shipment = $order->shipment;
        $assignments = $shipment?->assignments ?? collect();
        $riderName = fn (?DeliveryAssignment $assignment) => $assignment?->rider?->user?->name;

        // Hub parcels have separate pickup and delivery riders; direct parcels use one rider for both.
        $pickup = $shipment?->isHubFlow() ? $assignments->firstWhere('type', AssignmentType::Pickup) : $assignments->last();
        $delivery = $shipment?->proof?->rider?->user?->name
            ?? $riderName($shipment?->isHubFlow() ? $assignments->where('type', AssignmentType::Delivery)->last() : $assignments->last());
        $collection = $shipment?->collection;

        return [
            'id' => $order->id,
            'order_number' => $order->order?->order_number,
            'reference' => $order->reference,
            'seller' => $order->shop?->name,
            'customer' => $order->order?->customer?->name,
            'product_price' => $order->items_subtotal,
            'rider_fee' => $order->shipping_fee,
            'cod_collected' => $collection?->amount_collected,
            'admin_fee' => $order->admin_fee,
            'admin_fee_rate' => $order->admin_fee_rate,
            'seller_net' => $order->seller_earning,
            'logistics_partner' => $shipment?->logisticsPartner?->name,
            'pickup_rider' => $riderName($pickup),
            'delivery_rider' => $delivery,
            'status' => $order->status->value,
            'completed_at' => $order->completed_at?->toIso8601String(),
            'remittance_status' => match (true) {
                $collection !== null => $collection->status->value,
                $shipment && bccomp((string) $shipment->cod_amount, '0', 2) === 0 => 'prepaid',
                default => 'not_collected',
            },
            'remittance_label' => $collection?->status->label() ?? ($shipment && bccomp((string) $shipment->cod_amount, '0', 2) === 0 ? 'Prepaid' : 'Not collected'),
        ];
    }
}
