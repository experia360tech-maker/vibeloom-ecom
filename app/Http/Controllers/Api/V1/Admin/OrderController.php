<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\UpdateVendorOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\VendorOrder;
use App\Services\OrderFulfillmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function __construct(private OrderFulfillmentService $fulfillment) {}

    private function detail(string $id): Order
    {
        return Order::with(['user', 'vendorOrders.vendor.vendorProfile', 'vendorOrders.items'])->findOrFail($id);
    }

    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'in:pending,confirmed,shipped,delivered,cancelled'],
            'payment_status' => ['nullable', 'in:pending,paid,failed,refunded'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $orders = Order::with(['user', 'items'])
            ->withCount('items')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->payment_status, fn ($q, $s) => $q->where('payment_status', $s))
            ->when($request->filled('vendor_id'), fn ($q) => $q->whereHas(
                'vendorOrders',
                fn ($v) => $v->where('vendor_id', $request->vendor_id)
            ))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('placed_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('placed_at', '<=', $request->to))
            ->when($request->search, fn ($q, $s) => $q->where(function ($w) use ($s) {
                $w->where('order_number', 'like', "%{$s}%")
                    ->orWhere('ship_name', 'like', "%{$s}%")
                    ->orWhere('ship_phone', 'like', "%{$s}%")
                    ->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%{$s}%"));
            }))
            ->orderByDesc('id')
            ->paginate(min($request->integer('per_page', 15), 100));

        return OrderResource::collection($orders);
    }

    public function show(string $order)
    {
        return new OrderResource($this->detail($order));
    }

    // Cash on delivery: mark the money as received (or undo it)
    public function updatePayment(Request $request, string $order): JsonResponse|OrderResource
    {
        $data = $request->validate([
            'payment_status' => ['required', 'in:pending,paid'],
        ]);

        return DB::transaction(function () use ($order, $data) {
            $found = Order::lockForUpdate()->findOrFail($order);
            abort_if(DB::table('order_returns')->whereIn('order_item_id', $found->items()->select('id'))->where('status', '!=', 'rejected')->exists(), 422, 'Order has returns.');

            if ($data['payment_status'] === 'paid' && $found->status === OrderStatus::Cancelled) {
                $message = 'A cancelled order cannot be marked as paid.';

                return response()->json([
                    'message' => $message,
                    'errors' => ['payment_status' => [$message]],
                ], 422);
            }

            $paid = $data['payment_status'] === 'paid';

            $found->update([
                'payment_status' => $paid ? PaymentStatus::Paid : PaymentStatus::Pending,
                'paid_at' => $paid ? now() : null,
            ]);

            return new OrderResource($this->detail($order));
        });
    }

    // The admin can move any vendor's part of an order (same rules as the vendor)
    public function updateVendorOrderStatus(UpdateVendorOrderStatusRequest $request, string $order, string $vendorOrder): OrderResource
    {
        $part = VendorOrder::where('order_id', $order)->findOrFail($vendorOrder);

        $this->fulfillment->update(
            $part,
            OrderStatus::from($request->input('status')),
            $request->only(['tracking_number', 'carrier', 'reason'])
        );

        return new OrderResource($this->detail($order));
    }

    public function update(Request $request, string $order): OrderResource
    {
        $data = $request->validate([
            'ship_name' => 'sometimes|required|string|max:150',
            'ship_phone' => 'sometimes|required|string|max:20',
            'ship_address_line1' => 'sometimes|required|string|max:255',
            'ship_address_line2' => 'nullable|string|max:255',
            'ship_landmark' => 'nullable|string|max:255',
            'ship_city' => 'sometimes|required|string|max:100',
            'ship_state' => 'sometimes|required|string|max:100',
            'ship_postal_code' => 'sometimes|required|string|max:20',
            'ship_country' => 'sometimes|required|string|size:2',
            'notes' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($order, $data): OrderResource {
            $item = Order::lockForUpdate()->findOrFail($order);
            abort_unless($item->status === OrderStatus::Pending && ! $item->vendorOrders()->where('status', '!=', 'pending')->exists(), 422, 'Only fully pending orders can be edited.');
            $item->update($data);

            return new OrderResource($this->detail($order));
        });
    }

    public function destroy(string $order): JsonResponse
    {
        return DB::transaction(function () use ($order): JsonResponse {
            $item = Order::lockForUpdate()->findOrFail($order);
            abort_unless($item->status === OrderStatus::Cancelled
                && in_array($item->payment_status, [PaymentStatus::Pending, PaymentStatus::Failed], true)
                && ! $item->paid_at
                && ! $item->vendorOrders()->where('status', '!=', 'cancelled')->exists()
                && ! DB::table('order_returns')->whereIn('order_item_id', $item->items()->select('id'))->exists()
                && ! DB::table('coupon_usages')->where('order_id', $item->id)->exists(),
                422, 'Only fully cancelled unpaid orders without returns or coupon usage can be deleted.');
            $item->delete();

            return response()->json(['message' => 'Order deleted.']);
        });
    }
}
