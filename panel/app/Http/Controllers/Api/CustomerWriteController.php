<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiError;
use App\Http\Resources\Api\CustomerResource;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Package;
use App\Notify\Events;
use App\Support\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Creating and changing customers through the API (E-266). The external
 * system keeps the master data; name, company, e-mail address and language
 * can only be written, no answer contains them.
 *
 * Only the record of the customer is touched: never his access to the
 * customer area or Pocket ID, so a leaked token cannot take over a login.
 * Deleting and suspending stay in the panel.
 *
 * The audit log gets the names of changed fields, never their values
 * (docs/SICHERHEIT.md, "Kundenbereich", rule 7).
 */
class CustomerWriteController extends ApiController
{
    /** Two requests at once may pick the same panel number. */
    private const ATTEMPTS = 3;

    /**
     * Creates a customer. If the number is taken already, the answer is a
     * 409 with the ID of that customer and nothing about him changes, so
     * the external system can repeat a request whose answer got lost.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'external_id' => ['required', 'string', 'regex:'.Customer::EXTERNAL_ID_PATTERN],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'company' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'locale' => ['sometimes', 'string', Rule::in(Customer::LOCALES)],
        ]);

        for ($attempt = 1; ; $attempt++) {
            $existing = Customer::firstWhere('external_id', $data['external_id']);
            if ($existing !== null) {
                return $this->conflict($request, $existing, $data);
            }

            $customer = new Customer(['locale' => 'de']);
            $customer->forceFill($data);
            try {
                $customer->save();
                break;
            } catch (UniqueConstraintViolationException $e) {
                // Another request was faster: with the same external number
                // the next round finds its customer, with the same panel
                // number it takes the next one.
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }

        $token = ApiToken::current();
        Audit::record('customer.created', $customer, ['number' => $customer->display_number], token: $token);
        if ($customer->package_id !== null) {
            Audit::record('customer.package_changed', $customer, ['old' => null, 'new' => $customer->package?->name], token: $token);
        }
        Events::customerCreatedByApi($customer);

        return $this->answer($customer)->response($request)->setStatusCode(201);
    }

    /**
     * Changes the fields that were sent. The external number connects both
     * systems and stays.
     */
    public function update(Request $request, string $customer): CustomerResource
    {
        $owner = Customer::findOrFail(strtolower($customer));
        $data = $this->validated($request, [
            'external_id' => ['missing'],
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'company' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255'],
            'locale' => ['sometimes', 'required', 'string', Rule::in(Customer::LOCALES)],
        ]);

        $oldPackage = $owner->package?->name;
        $owner->forceFill($data);
        $changed = array_keys($owner->getDirty());
        $owner->settleApiConflict(array_keys($data));
        $owner->save();

        $token = ApiToken::current();
        $fields = array_values(array_diff($changed, ['package_id']));
        if ($fields !== []) {
            Audit::record('customer.updated', $owner, ['number' => $owner->display_number, 'fields' => implode(', ', $fields)], token: $token);
        }
        if (in_array('package_id', $changed, true)) {
            Audit::record('customer.package_changed', $owner, ['old' => $oldPackage, 'new' => $owner->load('package')->package?->name], token: $token);
        }

        return $this->answer($owner);
    }

    /**
     * The customer exists. Data that differs from what the panel has is
     * noted for the administrators (names of the fields only); a plain
     * repetition leaves no note and ends an older one.
     *
     * @param  array<string, string|null>  $data
     */
    private function conflict(Request $request, Customer $existing, array $data): JsonResponse
    {
        $different = [];
        foreach ($data as $field => $value) {
            if ($field !== 'external_id' && $existing->getAttribute($field) !== $value) {
                $different[] = $field;
            }
        }

        if ($different !== ($existing->api_conflict_fields ?? [])) {
            $existing->setApiConflict($different);
            if ($different !== []) {
                Audit::record('customer.api_conflict', $existing, [
                    'number' => $existing->display_number,
                    'fields' => implode(', ', $different),
                ], token: ApiToken::current());
            }
        }

        return ApiError::response(409, 'conflict', $request, extra: ['id' => $existing->id]);
    }

    /**
     * The checked fields that were sent, in the form the panel stores.
     *
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, string|null>
     */
    private function validated(Request $request, array $rules): array
    {
        $data = $request->validate($rules + [
            // Exact match on the ID; upper and lower case do not matter.
            'package_id' => ['bail', 'sometimes', 'nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (! Package::whereKey(strtolower((string) $value))->exists()) {
                    $fail(__('validation.exists', ['attribute' => $attribute]));
                }
            }],
        ]);
        foreach (['email', 'package_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }

        return $data;
    }

    private function answer(Customer $customer): CustomerResource
    {
        return new CustomerResource(CustomerController::query()->findOrFail($customer->id));
    }
}
