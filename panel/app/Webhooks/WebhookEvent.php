<?php

namespace App\Webhooks;

/**
 * Events the panel reports to the external system (E-269). Within v1 of
 * the API events are only added.
 */
enum WebhookEvent: string
{
    case SiteCreated = 'site.created';
    case SiteActive = 'site.active';
    case SiteFailed = 'site.failed';
    case SiteSuspended = 'site.suspended';
    case SiteUnsuspended = 'site.unsuspended';
    case SiteDomainChanged = 'site.domain_changed';
    case SiteAssigned = 'site.assigned';
    case SiteUnassigned = 'site.unassigned';
    case SiteDeleted = 'site.deleted';
    case CertificateExpiring = 'certificate.expiring';
    case CertificateExpired = 'certificate.expired';
    case StorageThreshold = 'storage.threshold';
    case BackupFailed = 'backup.failed';

    public function label(): string
    {
        return __('webhooks.events.'.str_replace('.', '_', $this->value));
    }
}
