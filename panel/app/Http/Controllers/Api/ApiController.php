<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Shared parts of the API controllers (E-261).
 */
abstract class ApiController extends Controller
{
    public const PER_PAGE = 50;

    public const MAX_PER_PAGE = 100;

    /**
     * Page size from ?per_page, 1 to MAX_PER_PAGE; anything else is a 422.
     */
    protected function perPage(Request $request): int
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return (int) ($validated['per_page'] ?? self::PER_PAGE);
    }
}
