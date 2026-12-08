<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Tanggal bayar tidak bisa diubah; pesannya siap ditampilkan ke pengguna.
 */
class PaymentDateException extends RuntimeException
{
}
