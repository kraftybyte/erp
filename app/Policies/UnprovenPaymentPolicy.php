<?php

namespace App\Policies;

use App\Models\UnprovenPayment;
use App\Models\User;

/**
 * Finance → Pembayaran tanpa bukti, lewat izin Shield (Roles → Unproven Payment).
 * Update = mencocokkan/mencatat dan menandai beres. Barisnya dibuat dari
 * unggahan mutasi, tidak dibuat atau dihapus manual.
 */
class UnprovenPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view_any_unproven::payment');
    }

    public function view(User $user, UnprovenPayment $payment): bool
    {
        return $user->can('view_any_unproven::payment');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, UnprovenPayment $payment): bool
    {
        return $user->can('update_unproven::payment');
    }

    public function delete(User $user, UnprovenPayment $payment): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
