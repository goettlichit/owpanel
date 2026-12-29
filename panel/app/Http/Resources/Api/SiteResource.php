<?php

namespace App\Http\Resources\Api;

use App\Api\Format;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A website of a customer in the API (E-261). Only the fields listed
 * here leave the panel: never the server, the Linux user, paths,
 * addresses, a move in progress, tasks or the note of a suspension
 * (docs/SICHERHEIT.md, "API und Webhooks", rule 9).
 *
 * panel_url is the link behind "Verwalten" on the homepage (E-130).
 *
 * Expects the count databases_count and the relation server (see
 * SiteController::query).
 *
 * @mixin Site
 */
class SiteResource extends JsonResource
{
    /**
     * Lists without the HTML labels of the page navigation.
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): ApiCollection
    {
        return new ApiCollection($resource, static::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'domain' => $this->domain,
            'www' => (bool) $this->www,
            'type' => $this->type,
            'php_version' => $this->isStatic() ? null : $this->php_version,
            'status' => $this->status->value,
            'suspended' => $this->isSuspended(),
            'certificate' => [
                'state' => $this->certificateState(),
                'expires_at' => $this->tls ? Format::time($this->certificate_expires_at) : null,
            ],
            'usage' => [
                'files_bytes' => $this->usage_measured_at === null ? null : (int) $this->usage_files_bytes,
                'databases_bytes' => $this->usage_measured_at === null ? null : (int) $this->usage_db_bytes,
                'measured_at' => Format::time($this->usage_measured_at),
            ],
            // Only state and time (E-270): no cause, no place, no snapshots.
            'backup' => [
                'state' => $this->backupState(),
                'last_success_at' => Format::time($this->backup_succeeded_at),
            ],
            'databases' => (int) $this->databases_count,
            'panel_url' => Format::manageUrl($this->resource),
            'created_at' => Format::time($this->created_at),
        ];
    }
}
