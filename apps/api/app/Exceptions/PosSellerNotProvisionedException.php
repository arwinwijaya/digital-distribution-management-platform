<?php

namespace App\Exceptions;

use RuntimeException;

/** The technical POS seller outlet has not been provisioned (php artisan pos:provision-seller). */
class PosSellerNotProvisionedException extends RuntimeException {}
