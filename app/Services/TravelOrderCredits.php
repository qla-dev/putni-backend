<?php

namespace App\Services;

use App\Models\TravelOrder;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class TravelOrderCredits
{
    // The caller's transaction covers both the debit and the order write.
    public function chargeCreation(User $user, bool $premium): int
    {
        $account = $this->lockAccount($user);
        $cost = TravelOrder::CREATION_CREDITS + ($premium ? TravelOrder::PREMIUM_UPGRADE_CREDITS : 0);
        $this->debit($account, $cost);

        return $account->ai_order_credits;
    }

    // Android build 16 sends four single-credit requests before the order PATCH.
    // They have no order ID. Only the same member using the same balance may
    // redeem these payments, and retries cannot fund more than one upgrade.
    public function prepayUpgradeCredit(User $user): void
    {
        $account = $this->lockAccount($user);
        $pending = $this->prepayments($user, $account);
        $paid = (int) $pending->value('credits');
        if ($paid >= TravelOrder::PREMIUM_UPGRADE_CREDITS) {
            return;
        }

        $this->debit($account, 1);
        if ($paid > 0) {
            $pending->increment('credits', 1, ['updated_at' => now()]);
        } else {
            $pending->insert([
                'user_id' => $user->id,
                'account_id' => $account->id,
                'credits' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function chargeUpgrade(User $user): void
    {
        $account = $this->lockAccount($user);
        $pending = $this->prepayments($user, $account);
        $paid = (int) $pending->value('credits');
        $this->debit($account, TravelOrder::PREMIUM_UPGRADE_CREDITS - $paid);
        if ($paid > 0) {
            $pending->delete();
        }
    }

    private function lockAccount(User $user): User
    {
        return User::query()->lockForUpdate()->findOrFail($user->creditAccount()->id);
    }

    private function prepayments(User $user, User $account): Builder
    {
        return DB::table('premium_upgrade_prepayments')
            ->where('user_id', $user->id)
            ->where('account_id', $account->id)
            ->lockForUpdate();
    }

    private function debit(User $account, int $cost): void
    {
        if ($cost <= 0) {
            return;
        }
        if ($account->ai_order_credits < $cost) {
            abort(422, $cost === 1
                ? 'No AI order credits remain.'
                : "Nedovoljno kredita. Potrebno je još {$cost}.");
        }
        $account->decrement('ai_order_credits', $cost);
    }
}
