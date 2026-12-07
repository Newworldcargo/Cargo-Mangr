<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CurrencyExchangeRate;

class CurrencyExchangeController extends Controller
{
    private const PARCEL_PAIR = ['from_currency' => 'USD', 'to_currency' => 'ZMW'];

    public function updateRates(Request $request)
    {
        $data = $request->validate([
            'exchange_rate' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,9}(\.\d{1,6})?$/D'],
        ]);

        CurrencyExchangeRate::upsert([self::PARCEL_PAIR + $data], ['from_currency', 'to_currency'], ['exchange_rate']);
        return back()->with('success', 'Parcel exchange rate updated.');
    }

    public function reset(Request $request)
    {
        CurrencyExchangeRate::where(self::PARCEL_PAIR)->delete();
        return response()->json(['success' => 'Parcel exchange rate reset.']);
    }

}
