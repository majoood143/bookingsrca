<?php

namespace App\Services;

use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What each staff member collected for bookings, by the time the money changed hands (not the
 * event date). A refund is taken off the person who made it, on the day it was made. Online
 * gateway payments are nobody's cash and are left out.
 */
class StaffCollections
{
    public const OFFICE = 'office';

    // "Partial" is how the booking wizard may record a part payment: the method is unknown.
    private const COLUMNS = ['cash' => 'cash', 'credit_debit' => 'visa', 'partial' => 'other'];

    private const EMPTY = ['sales' => 0, 'cash' => 0.0, 'visa' => 0.0, 'other' => 0.0, 'cash_refunds' => 0.0, 'visa_refunds' => 0.0];

    /**
     * @param  int|string|null  $accessPoint  an access point id, self::OFFICE for sales made elsewhere, or null for all
     * @return Collection<int, array{user_id: int, name: string, sales: int, cash: float, visa: float, other: float, cash_refunds: float, visa_refunds: float, cash_to_hand_over: float, visa_net: float}> by user id, in name order
     */
    public function between(Carbon $from, Carbon $to, ?int $userId = null, int|string|null $accessPoint = null): Collection
    {
        $payments = fn (string $personColumn, string $dateColumn): Builder => BookingPayment::query()
            ->join('bookings', 'bookings.id', '=', 'booking_payments.booking_id')
            ->whereIn('booking_payments.payment_method', array_keys(self::COLUMNS))
            ->whereNotNull($personColumn)
            ->whereBetween($dateColumn, [$from, $to])
            ->when($userId, fn ($query) => $query->where($personColumn, $userId))
            ->when($accessPoint === self::OFFICE, fn ($query) => $query->whereNull('bookings.access_point_id'))
            ->when($accessPoint && $accessPoint !== self::OFFICE, fn ($query) => $query->where('bookings.access_point_id', $accessPoint));

        $byPerson = fn (Builder $query, string $personColumn) => $query->toBase()
            ->selectRaw("{$personColumn} as user_id, booking_payments.payment_method as method, SUM(booking_payments.amount) as amount")
            ->groupBy($personColumn, 'booking_payments.payment_method')
            ->get();

        $rows = [];

        foreach ($byPerson($payments('booking_payments.recorded_by', 'booking_payments.created_at'), 'booking_payments.recorded_by') as $row) {
            $rows[$row->user_id] ??= self::EMPTY;
            $rows[$row->user_id][self::COLUMNS[$row->method]] = (float) $row->amount;
        }

        $sales = $payments('booking_payments.recorded_by', 'booking_payments.created_at')->toBase()
            ->selectRaw('booking_payments.recorded_by as user_id, COUNT(DISTINCT booking_payments.booking_id) as sales')
            ->groupBy('booking_payments.recorded_by')
            ->pluck('sales', 'user_id');
        foreach ($sales as $id => $count) {
            $rows[$id]['sales'] = (int) $count;
        }

        $refunds = $payments('bookings.refunded_by', 'bookings.refunded_at')
            ->where('bookings.status', Booking::STATUS_REFUNDED)
            ->where('booking_payments.payment_method', '!=', 'partial');
        foreach ($byPerson($refunds, 'bookings.refunded_by') as $row) {
            $rows[$row->user_id] ??= self::EMPTY;
            $rows[$row->user_id][self::COLUMNS[$row->method].'_refunds'] = (float) $row->amount;
        }

        $names = User::whereIn('id', array_keys($rows))->pluck('name', 'id');

        return collect($rows)
            ->map(fn (array $row, int $id) => ['user_id' => $id, 'name' => (string) ($names[$id] ?? '')] + $row + [
                'cash_to_hand_over' => round($row['cash'] - $row['cash_refunds'], 3),
                'visa_net' => round($row['visa'] - $row['visa_refunds'], 3),
            ])
            ->sortBy('name');
    }

    /**
     * The same money added up per access point. Only those with sales or refunds in the period,
     * switched off ones too.
     *
     * @return Collection<int, array{name: string, sales: int, cash_to_hand_over: float, visa_net: float}> by access point id
     */
    public function perAccessPoint(Carbon $from, Carbon $to): Collection
    {
        // shortcut: four small queries per access point, group them in SQL if there are ever dozens.
        return AccessPoint::orderBy('id')->get()->keyBy('id')
            ->map(fn (AccessPoint $point) => [$point, $this->between($from, $to, accessPoint: $point->id)])
            ->filter(fn (array $pair) => $pair[1]->isNotEmpty())
            ->map(fn (array $pair) => [
                'name' => $pair[0]->name,
                'sales' => $pair[1]->sum('sales'),
                'cash_to_hand_over' => round($pair[1]->sum('cash_to_hand_over'), 3),
                'visa_net' => round($pair[1]->sum('visa_net'), 3),
            ]);
    }
}
