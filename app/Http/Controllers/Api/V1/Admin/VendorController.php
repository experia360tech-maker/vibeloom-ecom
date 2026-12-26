<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\VendorStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RejectVendorRequest;
use App\Models\Product;
use App\Models\VendorOrder;
use App\Models\VendorProfile;
use App\Notifications\VendorApprovedNotification;
use App\Notifications\VendorRejectedNotification;
use App\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendors = VendorProfile::with('user')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(15);

        return response()->json($vendors);
    }

    public function show(VendorProfile $vendor): JsonResponse
    {
        return response()->json($vendor->load('user', 'approver'));
    }

    public function approve(Request $request, VendorProfile $vendor): JsonResponse
    {
        $vendor->update([
            'status' => VendorStatus::Approved,
            'rejection_reason' => null,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        $vendor->load('user');
        Notifier::send($vendor->user, new VendorApprovedNotification($vendor));

        return response()->json(['message' => 'Vendor approved.', 'vendor' => $vendor]);
    }

    public function reject(RejectVendorRequest $request, VendorProfile $vendor): JsonResponse
    {
        $vendor->update([
            'status' => VendorStatus::Rejected,
            'rejection_reason' => $request->reason,
            'approved_by' => null,
            'approved_at' => null,
        ]);

        $vendor->load('user');
        Notifier::send($vendor->user, new VendorRejectedNotification($vendor));

        return response()->json(['message' => 'Vendor rejected.', 'vendor' => $vendor]);
    }

    public function update(Request $request, VendorProfile $vendor): JsonResponse
    {
        $vendor->update($request->validate([
            'business_name' => 'sometimes|required|string|max:255',
            'business_phone' => 'nullable|string|max:20',
            'address_line' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'sometimes|required|string|size:2',
        ]));

        return response()->json($vendor->load('user'));
    }

    public function destroy(VendorProfile $vendor): JsonResponse
    {
        return DB::transaction(function () use ($vendor): JsonResponse {
            $user = $vendor->user()->where('role', 'vendor')->lockForUpdate()->firstOrFail();
            abort_if(VendorOrder::where('vendor_id', $user->id)->exists(), 422, 'Vendors with orders cannot be deleted.');
            abort_if(Product::where('vendor_id', $user->id)->exists(), 422, 'Delete the vendor listings first.');
            $user->tokens()->delete();
            $user->delete();

            return response()->json(['message' => 'Vendor deleted.']);
        });
    }
}
