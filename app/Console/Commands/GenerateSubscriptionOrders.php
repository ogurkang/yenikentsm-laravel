<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Orders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

#[Signature('subscriptions:generate-orders {--date= : İşlenecek tarih (YYYY-MM-DD)}')]
#[Description('Vadesi gelen abonelikler için mükerrer olmayan siparişler üretir.')]
final class GenerateSubscriptionOrders extends Command
{
    public function __construct(private readonly Orders $orders)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $runDate = $this->option('date') === null ? Carbon::today('Europe/Istanbul') : Carbon::createFromFormat('Y-m-d', (string) $this->option('date'), 'Europe/Istanbul')->startOfDay();
        $subscriptions = DB::table('subscriptions')->where('status', 'active')->whereDate('next_order_date', '<=', $runDate->toDateString())->pluck('id');
        $created = 0;
        foreach ($subscriptions as $subscriptionId) {
            try {
                if ($this->generate((int) $subscriptionId, $runDate)) {
                    $created++;
                }
            } catch (Throwable $exception) {
                $this->error('Abonelik #'.$subscriptionId.' işlenemedi: '.$exception->getMessage());
            }
        }
        $this->info($created.' abonelik siparişi üretildi.');

        return self::SUCCESS;
    }

    private function generate(int $subscriptionId, Carbon $runDate): bool
    {
        return DB::transaction(function () use ($subscriptionId, $runDate): bool {
            $subscription = DB::table('subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first();
            if ($subscription === null || $subscription->status !== 'active' || $subscription->next_order_date > $runDate->toDateString()) {
                return false;
            }
            if (DB::table('subscription_occurrences')->where(['subscription_id' => $subscriptionId, 'order_date' => $subscription->next_order_date])->exists()) {
                return false;
            }
            $actorId = DB::table('company_memberships')->where(['company_id' => $subscription->company_id, 'active' => true])->orderByDesc('is_owner')->value('user_id');
            $actor = $actorId === null ? null : User::find($actorId);
            if ($actor === null) {
                throw new \RuntimeException('Etkin firma kullanıcısı bulunamadı.');
            }
            $items = DB::table('subscription_items')->where('subscription_id', $subscriptionId)->get(['product_id', 'quantity', 'fixed_unit_price']);
            if ($items->isEmpty()) {
                throw new \RuntimeException('Abonelikte ürün bulunamadı.');
            }
            $order = $this->orders->create($subscription->company_id, $subscription->customer_id, [
                'operation' => (string) Str::uuid(), 'channel' => $subscription->channel, 'price_channel' => $subscription->price_channel,
                'delivery_type' => $subscription->delivery_type, 'address_id' => $subscription->address_id, 'preferred_date' => $subscription->next_order_date,
                'preferred_start' => $subscription->preferred_start, 'preferred_end' => $subscription->preferred_end, 'note' => $subscription->note,
                'price_overrides' => $subscription->pricing_mode === 'fixed' ? $items->mapWithKeys(fn (object $item): array => [(int) $item->product_id => (string) $item->fixed_unit_price])->all() : [],
                'lines' => $items->map(fn (object $item): array => ['product_id' => (int) $item->product_id, 'quantity' => (int) $item->quantity])->all(),
            ], $actor);
            DB::table('subscription_occurrences')->insert(['subscription_id' => $subscriptionId, 'order_date' => $subscription->next_order_date, 'order_id' => $order, 'created_at' => now(), 'updated_at' => now()]);
            $nextDate = $this->nextDate(Carbon::parse($subscription->next_order_date), $subscription);
            DB::table('subscriptions')->where('id', $subscriptionId)->update(['next_order_date' => $nextDate->toDateString(), 'status' => $subscription->end_date !== null && $nextDate->gt(Carbon::parse($subscription->end_date)) ? 'completed' : 'active', 'updated_at' => now()]);

            return true;
        });
    }

    private function nextDate(Carbon $date, object $subscription): Carbon
    {
        if ($subscription->frequency === 'daily') {
            return $date->copy()->addDay();
        }
        if ($subscription->frequency === 'weekly') {
            return $date->copy()->addWeek();
        }
        if ($subscription->frequency === 'biweekly') {
            return $date->copy()->addWeeks(2);
        }
        if ($subscription->frequency === 'monthly') {
            return $date->copy()->addMonthNoOverflow();
        }
        if ($subscription->frequency === 'custom') {
            return $date->copy()->addDays((int) $subscription->interval_days);
        }
        $days = json_decode((string) $subscription->weekdays, true, 8, JSON_THROW_ON_ERROR);
        $next = $date->copy()->addDay();
        while (! in_array($next->dayOfWeekIso, $days, true)) {
            $next->addDay();
        }

        return $next;
    }
}
