<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Thrown when a guest group still referenced by gift envelopes is deleted. Laravel calls
 * render() automatically, so controllers need no try/catch.
 */
final class GuestGroupInUseException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            __('This group is still used by gift envelopes, including deleted ones. Move them to another group first.'),
            previous: $previous,
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'guest_group_in_use',
        ], Response::HTTP_CONFLICT);
    }
}
