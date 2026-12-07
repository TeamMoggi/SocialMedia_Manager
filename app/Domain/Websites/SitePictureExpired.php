<?php

namespace App\Domain\Websites;

use RuntimeException;

/** Meta's picture link has expired (403/404): read a fresh link and try again. */
final class SitePictureExpired extends RuntimeException {}
