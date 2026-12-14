<?php
namespace App\Services\AI;

/** Raised when an athlete (or the seeded reference data) cannot support an evaluation. Mapped to HTTP 400. */
class InsufficientDataException extends \RuntimeException {}
