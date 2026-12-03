<?php

declare(strict_types=1);

namespace XpayZ;

/** A webhook delivery whose XpayZ-Signature header does not check out. Answer it with HTTP 400 or 401. */
class SignatureError extends \RuntimeException
{
}
