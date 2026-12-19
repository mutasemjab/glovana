<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Provider;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use DomainException;

class AppointmentWallet
{
    // Call inside the transaction that creates or locks the appointment.
    public function collect(Appointment $appointment): void
    {
        $this->readLegacyPayment($appointment);
        $total = round($appointment->total_prices, 2);
        $change = round($total - (float) $appointment->wallet_charged_amount, 2);
        if ($change != 0) {
            if ($appointment->wallet_provider_credit !== null) {
                throw new DomainException('Refund the settled payment before changing its amount.');
            }
            $user = User::lockForUpdate()->findOrFail($appointment->user_id);
            if ($change > 0 && round($user->balance - $change, 8) < 0) {
                throw new DomainException('Insufficient wallet balance');
            }
            $user->decrement('balance', $change);
            $description = $appointment->wallet_charged_amount === null ? 'Wallet payment' : 'Payment adjustment';
            $this->record('user_id', $user->id, -$change, "$description for appointment #{$appointment->number}");
        }
        $appointment->wallet_charged_amount = $total;
        $appointment->payment_status = 1;
        $appointment->save();
    }

    public function complete(Appointment $appointment): void
    {
        $provider = Provider::lockForUpdate()->findOrFail($appointment->providerType->provider_id);
        $this->collect($appointment);
        if ($appointment->wallet_provider_credit === null) {
            $rate = Setting::where('key', 'commission_of_admin')->value('value') ?? 1.5;
            $commission = round($appointment->wallet_charged_amount * $rate / 100, 2);
            $net = round($appointment->wallet_charged_amount - $commission, 2);
            $provider->increment('balance', $net);
            $this->record('provider_id', $provider->id, $net, "Payment from wallet appointment #{$appointment->number}");
            $this->record('admin_id', 1, $commission, "Commission from wallet appointment #{$appointment->number}");
            $appointment->wallet_provider_credit = $net;
        }
        $appointment->settlement_status = 2;
        $appointment->save();
    }

    public function refund(Appointment $appointment): void
    {
        $this->readLegacyPayment($appointment);
        if ($appointment->wallet_charged_amount === null) {
            return;
        }
        $charged = (float) $appointment->wallet_charged_amount;
        if ($appointment->wallet_provider_credit !== null) {
            $provider = Provider::lockForUpdate()->findOrFail($appointment->providerType->provider_id);
            $net = (float) $appointment->wallet_provider_credit;
            $provider->decrement('balance', $net);
            $this->record('provider_id', $provider->id, -$net, "Payment reversal for appointment #{$appointment->number}");
            $this->record('admin_id', 1, -round($charged - $net, 2), "Commission reversal for appointment #{$appointment->number}");
        }
        User::whereKey($appointment->user_id)->increment('balance', $charged);
        $this->record('user_id', $appointment->user_id, $charged, "Wallet refund for appointment #{$appointment->number}");
        $appointment->wallet_charged_amount = null;
        $appointment->wallet_provider_credit = null;
        $appointment->payment_status = 2;
        $appointment->settlement_status = 1;
        $appointment->save();
    }

    private function readLegacyPayment(Appointment $appointment): void
    {
        if ($appointment->wallet_charged_amount !== null || (int) $appointment->payment_status !== 1) {
            return;
        }
        // Older admin payments posted both entries. Other old flows set the paid flag alone.
        $ambiguous = Appointment::where('number', $appointment->number)->where('id', '!=', $appointment->id)->exists();
        $refunded = WalletTransaction::where('user_id', $appointment->user_id)
            ->where('type_of_transaction', 1)->where('note', "Refund for canceled appointment #{$appointment->number}")->exists();
        $debits = WalletTransaction::where('user_id', $appointment->user_id)
            ->where('type_of_transaction', 2)->where('note', "Payment for appointment #{$appointment->number}")->pluck('amount');
        $credits = WalletTransaction::where('provider_id', $appointment->providerType->provider_id)
            ->where('type_of_transaction', 1)->where('note', "Payment from wallet appointment #{$appointment->number}")->pluck('amount');
        $fees = WalletTransaction::where('admin_id', 1)
            ->where('type_of_transaction', 1)->where('note', "Commission from wallet appointment #{$appointment->number}")->pluck('amount');
        if ($ambiguous || $refunded || $debits->count() !== 1 || $credits->count() !== 1 || $fees->count() !== 1) {
            throw new DomainException('This historical wallet payment requires reconciliation.');
        }
        $gross = (float) $debits->first();
        $net = (float) $credits->first();
        $fee = (float) $fees->first();
        if ($gross !== round($gross, 2) || $net !== round($net, 2) || abs($gross - $net - $fee) > 0.000001) {
            throw new DomainException('This historical wallet payment requires reconciliation.');
        }
        $appointment->wallet_charged_amount = $gross;
        $appointment->wallet_provider_credit = $net;
    }

    private function record(string $owner, int $id, float $amount, string $note): void
    {
        if ($amount != 0) {
            WalletTransaction::create([
                $owner => $id, 'amount' => abs($amount),
                'type_of_transaction' => $amount > 0 ? 1 : 2, 'note' => $note,
            ]);
        }
    }
}
