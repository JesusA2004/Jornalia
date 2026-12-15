<?php

namespace App\Domain\Biometrics;

use RuntimeException;

/**
 * La revisión de un registro facial desde la app no procede (ya revisado,
 * autorrevisión o separación de funciones). El mensaje es visible para RH.
 */
final class FaceReviewException extends RuntimeException {}
