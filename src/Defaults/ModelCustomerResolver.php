<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Defaults;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Pdaleramirez\LaravelBookings\Bookings;
use Pdaleramirez\LaravelBookings\Contracts\CustomerResolver;
use Pdaleramirez\LaravelBookings\Models\BookingRequest;
use Pdaleramirez\LaravelBookings\Models\Customer;
use Pdaleramirez\LaravelBookings\Support\PhoneNumbers;

/**
 * The configured customer model. New customers are numbered `{customers.number_prefix}-000001`, counting
 * up per owner.
 */
final class ModelCustomerResolver implements CustomerResolver
{
    private const TRIES = 3;

    public function candidates(BookingRequest $request, int $limit = 5): array
    {
        $email = mb_strtolower(trim((string) $request->email));
        $phone = PhoneNumbers::e164($request->phone);

        if ($email === '' && $phone === null) {
            return [];
        }

        $matches = Bookings::model('customer')::query()
            ->where(function (Builder $query) use ($email, $phone): void {
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }

                if ($phone !== null) {
                    $query->orWhere('phone_e164', $phone);
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return $matches
            ->map(function (Customer $customer) use ($email, $phone): array {
                $byEmail = $email !== '' && mb_strtolower((string) $customer->email) === $email;
                $byPhone = $phone !== null && $customer->phone_e164 === $phone;

                return ['customer' => $customer, 'matched_on' => $byEmail && $byPhone ? 'email_phone' : ($byEmail ? 'email' : 'phone')];
            })
            ->sortBy(fn (array $match) => array_search($match['matched_on'], ['email_phone', 'email', 'phone'], true), SORT_REGULAR)
            ->take($limit)
            ->values()
            ->all();
    }

    public function create(BookingRequest $request): Customer
    {
        $name = trim((string) $request->name);
        $space = mb_strrpos($name, ' ');

        for ($try = 1; ; $try++) {
            try {
                return Bookings::model('customer')::query()->create([
                    Bookings::column('customer_no') => $this->nextNumber(),
                    'first_name' => $space === false ? $name : trim(mb_substr($name, 0, $space)),
                    'last_name' => $space === false ? '' : trim(mb_substr($name, $space + 1)),
                    'email' => filled($request->email) ? trim((string) $request->email) : null,
                    'phone' => filled($request->phone) ? trim((string) $request->phone) : null,
                    'phone_e164' => PhoneNumbers::e164($request->phone),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Two accepts numbered at once: take the next number.
                if ($try >= self::TRIES) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The owner's highest number plus one. A locking read: under REPEATABLE READ a plain read would see this
     * transaction's snapshot on every retry and miss a number another accept committed meanwhile. Numbers
     * are compared by length, then text, so CUS-1000000 follows CUS-999999.
     */
    private function nextNumber(): string
    {
        $prefix = (string) config('bookings.customers.number_prefix', 'CUS');
        $column = Bookings::column('customer_no');
        $query = Bookings::model('customer')::query();
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);
        $highest = $query
            ->withTrashed()
            ->where($column, 'like', $prefix.'-%')
            ->orderByRaw("LENGTH({$wrapped}) desc")
            ->orderByDesc($column)
            ->lockForUpdate()
            ->value($column);
        $next = $highest === null ? 1 : ((int) substr((string) $highest, strlen($prefix) + 1)) + 1;

        return sprintf('%s-%06d', $prefix, $next);
    }
}
