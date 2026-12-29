<?php

namespace App\Support\Security;

use RuntimeException;

/** An address that does not lead to the public internet (PublicPage). */
class AddressNotAllowed extends RuntimeException {}
