<?php
declare(strict_types=1);

namespace RouteJet\Auth;

/** A token failed structure, header or signature checks. The reason is never shown to clients. */
final class InvalidTokenException extends \RuntimeException
{
}
