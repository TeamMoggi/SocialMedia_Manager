<?php

namespace App\Domain\Websites;

use RuntimeException;

/** The picture could not be downloaded now (no connection, Meta's own trouble): try again later. */
final class SitePictureUnreachable extends RuntimeException {}
