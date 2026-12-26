<?php

namespace Modules\Servers\Linode;

use App\Models\Currency;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Public plan limits only. No provider credentials or wholesale prices in the storefront. */
final class StorePlans
{
    public static function cards(): array
    {
        $products = Product::query()->active()->where('server_type', 'linode')
            ->whereHas('group', fn ($q) => $q->where('hidden', false))
            ->with([
                'pricing', 'terms',
                'configOptionGroups.options' => fn ($q) => $q->where('hidden', false)->whereIn('option_name', [
                    'linode_backups|Backups', 'linode_private_ip|Private IPv4',
                ]),
                'configOptionGroups.options.subs' => fn ($q) => $q->where('hidden', false),
                'configOptionGroups.options.subs.pricing',
            ])->get();
        if ($products->isEmpty()) {
            return [];
        }

        $plans = self::catalogue();
        $currency = Currency::getDefault();
        $cards = [];
        foreach ($products as $product) {
            $cfg = $product->config_options;
            $cfg = is_string($cfg) ? json_decode($cfg, true) : $cfg;
            $cfg = is_array($cfg) ? $cfg : [];
            $type = trim((string) ($cfg['package_name'] ?? '')) ?: trim((string) ($cfg['linode_type'] ?? ''));
            $plan = $plans[$type] ?? [];
            $cycles = $product->pricedCycles($currency?->id);
            $cycle = array_key_first($cycles) ?: 'monthly';
            $pricedByOptions = method_exists($product, 'pricedByOptions') && $product->pricedByOptions();
            $features = [];
            $prices = [];
            foreach ($product->configOptionGroups as $group) {
                foreach ($group->options as $option) {
                    $key = explode('|', $option->option_name, 2)[0];
                    foreach ($option->subs as $sub) {
                        if (method_exists($sub, 'offeredOn') && !$sub->offeredOn($cycle)) {
                            continue;
                        }
                        $label = preg_replace('/\s+\([a-z0-9-]+\)$/i', '', $sub->displayName());
                        $price = $sub->priceFor($cycle);
                        if ($price > 0) {
                            $label .= ' (+'.display_money_fmt($price).')';
                            $prices[$sub->id] = display_price($price);
                        }
                        $features[$key][(int) $sub->id] = $label;
                    }
                }
            }
            $inboundGbps = self::configuredInboundGbps($cfg);
            $rows = self::rows($plan, $inboundGbps);
            foreach (['linode_backups' => ['ri-cloud-line', 'Backups'], 'linode_private_ip' => ['ri-lock-line', 'Private IPv4']] as $key => [$icon, $label]) {
                if (!empty($features[$key])) {
                    $rows[] = [$icon, $features[$key], $label];
                } elseif (!empty($cfg[$key])) {
                    $rows[] = [$icon, $label.' included'];
                }
            }
            if ($rows) {
                // A product priced by its options has no price of its own:
                // its 0 is not a "$0.00" plan price, and the core card shows
                // the option-based "from" price. Leave that price node alone
                // (the option pickers still update the configure link).
                $base = ! $pricedByOptions && isset($cycles[$cycle]) && $product->pay_type !== 'free'
                    ? display_price($cycles[$cycle])
                    : null;

                $cards[route('client.store.configure', $product, false)] = [
                    'rows' => $rows,
                    'base' => $base,
                    'prices' => $prices,
                ];
            }
        }

        return $cards;
    }

    private static function catalogue(): array
    {
        // One public catalogue shared by all plans. A successful response is
        // cached; a failure is never cached as success. The lock is
        // non-blocking: a concurrent cold miss uses the last good specs
        // instead of stampeding the public API from unauthenticated requests.
        $key = 'linode_store_specs_v1';
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $lock = Cache::lock($key.'_lock', 10);
            if (! $lock->get()) {
                return Cache::get('linode_store_last_specs_v1', []);
            }
        } catch (\Throwable) {
            // A cache store without lock support keeps the old best effort.
            $lock = null;
        }

        try {
            self::fetchIntoStoreCache();

            return Cache::get('linode_store_last_specs_v1', []);
        } finally {
            $lock?->release();
        }
    }

    /**
     * The bounded provider fetch plus cache writes the catalogue's lock-winning
     * path performs. Shared with the hourly warm so the two cannot drift.
     */
    private static function fetchIntoStoreCache(): void
    {
        // Another request may have filled the cache while we waited.
        $key = 'linode_store_specs_v1';
        if (is_array(Cache::get($key))) {
            return;
        }

        try {
            $response = Http::acceptJson()->timeout(3)->get(LinodeClient::BASE_URL.'/linode/types', ['page_size' => 500]);
            $data = $response->successful() ? $response->json('data') : [];
            $plans = [];
            foreach (is_array($data) ? $data : [] as $type) {
                if (empty($type['id'])) {
                    continue;
                }
                $plans[$type['id']] = array_intersect_key($type, array_flip([
                    'vcpus', 'memory', 'disk', 'network_in', 'network_out', 'transfer',
                ]));
            }
            if ($plans) {
                Cache::put($key, $plans, now()->addMinutes(10));
                Cache::put('linode_store_last_specs_v1', $plans, now()->addDays(7));
            }
        } catch (\Illuminate\Http\Client\ConnectionException) {
            // The store and order links must remain usable offline.
        }
    }

    /**
     * Hourly warm used by the module's bookkeeping. Skips while the store
     * specs are still fresh, otherwise performs the same bounded fetch and
     * cache writes as the storefront and never throws into the hourly work.
     */
    public static function warm(): void
    {
        if (is_array(Cache::get('linode_store_specs_v1'))) {
            return;
        }

        $key = 'linode_store_specs_v1';
        try {
            $lock = Cache::lock($key.'_lock', 10);
            if (! $lock->get()) {
                return;
            }
        } catch (\Throwable) {
            // A cache store without lock support keeps the old best effort.
            $lock = null;
        }

        try {
            self::fetchIntoStoreCache();
        } catch (\Throwable $e) {
            Log::warning('Linode store catalogue warm failed', ['reason' => $e->getMessage()]);
        } finally {
            $lock?->release();
        }
    }

    public static function configuredInboundGbps(array $cfg): ?float
    {
        if (isset($cfg['linode_inbound_gbps']) && is_numeric($cfg['linode_inbound_gbps'])) {
            $value = (float) $cfg['linode_inbound_gbps'];

            return $value > 0 ? $value : null;
        }

        if (! isset($cfg['linode_inbound_mbps']) || ! is_numeric($cfg['linode_inbound_mbps'])) {
            return null;
        }

        // The known legacy value 40 was entered as Gbps. Every other legacy
        // value was Mbps and is converted without rounding.
        $legacy = (float) $cfg['linode_inbound_mbps'];

        return $legacy > 0 ? ($legacy === 40.0 ? 40.0 : $legacy / 1000) : null;
    }

    private static function rows(array $plan, ?float $inbound): array
    {
        $rows = [];
        // Linode type network_out is in Mbps; convert provider values to Gbps
        // for consistent store display. network_in isn't normally published.
        $speed = fn ($gbps) => rtrim(rtrim(number_format($gbps, 3, '.', ''), '0'), '.').' Gbps';
        if (!empty($plan['memory'])) {
            $rows[] = ['ri-ram-2-line', ($plan['memory'] / 1024).' GB RAM'];
        }
        if (!empty($plan['vcpus'])) {
            $rows[] = ['ri-cpu-line', $plan['vcpus'].' vCPU'.($plan['vcpus'] > 1 ? 's' : '')];
        }
        if (!empty($plan['disk'])) {
            $rows[] = ['ri-hard-drive-2-line', ($plan['disk'] / 1024).' GB SSD storage'];
        }
        if (!empty($plan['transfer'])) {
            $gb = $plan['transfer'];
            $rows[] = ['ri-exchange-line', ($gb >= 1000 ? ($gb / 1000).' TB' : $gb.' GB').' monthly transfer'];
        }
        if ($plan || $inbound) {
            // The public types endpoint normally only reports outbound Mbps.
            $inbound = $inbound ?: ((float) ($plan['network_in'] ?? 0) / 1000 ?: 40);
            $rows[] = ['ri-arrow-down-line', $speed($inbound).' inbound'];
        }
        if (!empty($plan['network_out'])) {
            $rows[] = ['ri-arrow-up-line', $speed((float) $plan['network_out'] / 1000).' outbound'];
        }
        return $rows;
    }
}
