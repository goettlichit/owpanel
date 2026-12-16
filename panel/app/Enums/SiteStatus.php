<?php

namespace App\Enums;

/**
 * State of a website. The values match the keys in lang/{de,en}/status.php
 * and <x-status-badge>.
 *
 * pending:  site-create is queued or running
 * active:   site-create succeeded
 * failed:   the last site-create or site-delete failed, see its task
 * deleting: site-delete is queued or running; on success the row is removed
 *
 * A suspension is not a state but its own columns (suspended_at, E-127),
 * so a suspended website keeps its state; the API shows both (E-262).
 */
enum SiteStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Failed = 'failed';
    case Deleting = 'deleting';
}
