<?php

namespace App\Modules\Core\Events;

// Fired after an ad account is linked to a client. The TikTok module listens to this to run ensurePixel (agency-join did).
class AgencyInviteAccepted
{
    public function __construct(public string $clientId, public string $advertiserId) {}
}
