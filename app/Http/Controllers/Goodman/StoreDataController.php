<?php

declare(strict_types=1);

namespace App\Http\Controllers\Goodman;

use App\Models\Goodman\Course;
use App\Models\Goodman\Customer;
use App\Models\Goodman\ExternalOrder;
use App\Models\Goodman\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

final class StoreDataController
{
    public function customers(Request $request, Store $store): LengthAwarePaginator
    {
        return Customer::query()->where('store_id', $store->getKey())
            ->whereNotNull('started_at')->orderBy('user_id')->paginate($this->pageSize($request));
    }

    public function courses(Request $request, Store $store): LengthAwarePaginator
    {
        return Course::query()->where('store_id', $store->getKey())->orderBy('id')->paginate($this->pageSize($request));
    }

    public function orders(Request $request, Store $store): LengthAwarePaginator
    {
        return ExternalOrder::query()->from('goodman_external_orders as orders')
            ->leftJoin('goodman_external_order_context as context', function ($join): void {
                $join->on('context.store_id', '=', 'orders.store_id')->on('context.order_id', '=', 'orders.id');
            })
            ->select('orders.*')->selectRaw("COALESCE(context.currency, 'USD') AS currency")
            ->where('orders.store_id', $store->getKey())->orderByDesc('orders.id')->paginate($this->pageSize($request));
    }

    private function pageSize(Request $request): int
    {
        return max(1, min(100, $request->integer('per_page', 25)));
    }
}
