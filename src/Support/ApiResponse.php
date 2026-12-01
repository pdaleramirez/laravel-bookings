<?php

declare(strict_types=1);

namespace Pdaleramirez\LaravelBookings\Support;

use Illuminate\Http\JsonResponse;

/** The package's error and status answers: `{message, code, …extra}`. */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function error(int $status, string $message, string $code, array $extra = [], array $headers = []): JsonResponse
    {
        return new JsonResponse(['message' => $message, 'code' => $code, ...$extra], $status, $headers);
    }

    /** A request's 201: `{data: {id, reference, status}}`. */
    public static function requested(string $id, string $reference): JsonResponse
    {
        return new JsonResponse(['data' => ['id' => $id, 'reference' => $reference, 'status' => 'pending']], 201);
    }
}
