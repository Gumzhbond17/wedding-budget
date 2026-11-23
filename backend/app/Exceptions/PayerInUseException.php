<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Thrown when a payer still referenced by payments is deleted. Laravel calls render()
 * automatically, so controllers need no try/catch.
 */
final class PayerInUseException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            __('This payer is still used by payments, including those of deleted expenses. Choose another payer on them first.'),
            previous: $previous,
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'payer_in_use',
        ], Response::HTTP_CONFLICT);
    }
}
