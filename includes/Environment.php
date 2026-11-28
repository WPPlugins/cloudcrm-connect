<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
/** Fixed CloudCRM service origin used for requests and signatures. */
final class Environment
{
    public const ORIGIN='https://cloudcrm.dwoberland.de';
    public const VERSION='1.0.5';

    public static function ownsConnection(array $connection): bool
    {
        return ($connection['origin'] ?? '') === self::ORIGIN;
    }
}
