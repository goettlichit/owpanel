<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\Api\CustomerResource;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * The payment notice of a customer (E-263): the external system sets it
 * when an invoice is overdue and removes it when it is paid. The panel
 * shows its own text; the notice suspends nothing (E-165).
 *
 * PUT and DELETE can be repeated: setting an existing notice changes date
 * and reference, removing a missing one answers 204 as well.
 */
class PaymentNoticeController extends ApiController
{
    public function update(Request $request, string $customer): CustomerResource
    {
        $owner = Customer::findOrFail(strtolower($customer));
        $validated = $request->validate([
            'since' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['sometimes', 'nullable', 'string', 'regex:'.Customer::PAYMENT_REFERENCE_PATTERN],
        ]);

        $since = isset($validated['since']) ? Carbon::createFromFormat('Y-m-d', $validated['since'])->startOfDay() : null;
        $reference = $validated['reference'] ?? null;
        $new = ! $owner->hasPaymentNotice();
        $owner->setPaymentNotice($since, $reference);

        Audit::record('customer.payment_notice_set', $owner, [
            'number' => $owner->display_number,
            'since' => $since?->toDateString(),
            'reference' => $reference,
            'new' => $new,
        ], token: ApiToken::current());

        return new CustomerResource(CustomerController::query()->findOrFail($owner->id));
    }

    public function destroy(string $customer): Response
    {
        $owner = Customer::findOrFail(strtolower($customer));

        if ($owner->hasPaymentNotice()) {
            $owner->clearPaymentNotice();
            Audit::record('customer.payment_notice_cleared', $owner, ['number' => $owner->display_number], token: ApiToken::current());
        }

        return response()->noContent();
    }
}
