<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BusinessOrder\StoreBusinessOrderRequest;
use App\Http\Requests\BusinessOrder\UpdateBusinessOrderRequest;
use App\Models\BusinessOrder;
use App\Services\BusinessOrderService;
use App\Services\ShopifyImportService;
use App\Services\UnasImportService;
use App\Services\WooCommerceImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BusinessOrderController extends Controller
{
    public function __construct(
        private readonly BusinessOrderService $businessOrderService,
        private readonly ShopifyImportService $shopifyImportService,
        private readonly WooCommerceImportService $woocommerceImportService,
        private readonly UnasImportService $unasImportService,
    ) {}

    public function index(Request $request)
    {
        return response()->json(
            $this->businessOrderService->listForHousehold($request->user()->household),
        );
    }

    public function store(StoreBusinessOrderRequest $request)
    {
        return response()->json(
            $this->businessOrderService->create($request->user()->household, $request->validated()),
            201,
        );
    }

    public function update(UpdateBusinessOrderRequest $request, BusinessOrder $businessOrder)
    {
        abort_if($businessOrder->household_id !== $request->user()->household_id, 404);

        return response()->json(
            $this->businessOrderService->update(
                $request->user()->household,
                $businessOrder,
                $request->validated(),
                $request->only([
                    'channel',
                    'paymentMethod',
                    'provider',
                    'destination',
                    'invoiceId',
                    'paidDate',
                    'state',
                    'orderStatus',
                    'order_status',
                ]),
            ),
        );
    }

    public function destroy(Request $request, BusinessOrder $businessOrder)
    {
        abort_if($businessOrder->household_id !== $request->user()->household_id, 404);

        $this->businessOrderService->delete($businessOrder);

        return response()->json(null, 204);
    }

    public function shopifyImport(Request $request)
    {
        try {
            $result = $this->shopifyImportService->import($request->user());
            $status = $result['status'];
            unset($result['status']);

            return response()->json($result, $status);
        } catch (\Throwable $e) {
            Log::error('Shopify import failed', [
                'user_id' => $request->user()?->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'A Shopify import sikertelen. Ellenőrizd a bolt címét és a hozzáférési tokent, majd próbáld újra.',
            ], 500);
        }
    }

    public function woocommerceImport(Request $request)
    {
        try {
            $result = $this->woocommerceImportService->import($request->user());
        } catch (\Throwable $e) {
            Log::error('WooCommerce import failed', [
                'user_id' => $request->user()?->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'A WooCommerce import sikertelen. Próbáld újra később.',
            ], 500);
        }
        $status = $result['status'];
        unset($result['status']);

        return response()->json($result, $status);
    }

    public function unasImport(Request $request)
    {
        try {
            $result = $this->unasImportService->import($request->user());
        } catch (\Throwable $e) {
            Log::error('UNAS import failed', [
                'user_id' => $request->user()?->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'A UNAS import sikertelen. Próbáld újra később.',
            ], 500);
        }
        $status = $result['status'];
        unset($result['status']);

        return response()->json($result, $status);
    }
}
