<?php
/*
 * SkyScale — AMI client for web workers (php-fpm runs as www).
 */

namespace MikoPBX\AdminCabinet\Library;

use MikoPBX\Core\Asterisk\AsteriskManager;

/**
 * AsteriskManager::isAsteriskListening() inspects socket owners through
 * `netstat -p`, which is only visible to root. The admin cabinet runs under
 * www, so that pre-check always fails even though AMI is reachable on
 * localhost. We skip the pre-check and rely on the AMI login response.
 */
class WebAmiClient extends AsteriskManager
{
    protected function isAsteriskListening(): bool
    {
        return true;
    }
}
