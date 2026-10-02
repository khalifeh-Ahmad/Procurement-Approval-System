<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** The fixed currency list (decision D4), so clients never hard-code it. Every authenticated role. */
class CurrencyController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => config('procurement.currencies')]);
    }
}
