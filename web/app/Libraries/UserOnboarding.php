<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * First-User-is-Admin Onboarding & Role Governance helper.
 *
 * Detects when a fresh deployment has zero human (non-seed) users so the registration
 * screen can display an explicit SuperAdmin setup banner and the registration event hook
 * can deterministically promote the first human registrant to `superadmin`, leaving all
 * subsequent registrations in the standard `user` group.
 */
class UserOnboarding
{
    public const SEED_SUPERADMIN_EMAIL = 'superadmin@mpesa-analyzer.local';

    /**
     * Resolve the configured seed superadmin email (defaults to superadmin@mpesa-analyzer.local).
     */
    public static function getSeedSuperAdminEmail(): string
    {
        $configured = env('SUPERADMIN_EMAIL') ?: getenv('SUPERADMIN_EMAIL') ?: self::SEED_SUPERADMIN_EMAIL;
        return strtolower(trim((string) $configured));
    }

    /**
     * Count active (non-deleted) human users, excluding the default seeded superadmin account.
     */
    public static function countHumanUsers(): int
    {
        try {
            $db = \Config\Database::connect();
            if (! $db->tableExists('users')) {
                return 0;
            }

            $seedEmail = self::getSeedSuperAdminEmail();

            $row = $db->table('users u')
                ->select('COUNT(DISTINCT u.id) as cnt')
                ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'left')
                ->where('u.deleted_at', null)
                ->groupStart()
                    ->where('ai.secret !=', $seedEmail)
                    ->orWhere('ai.secret IS NULL', null, false)
                ->groupEnd()
                ->get()
                ->getRow();

            return (int) ($row->cnt ?? 0);
        } catch (\Throwable $e) {
            log_message('warning', 'UserOnboarding::countHumanUsers failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Returns true when no human user has registered yet (the next registrant will be SuperAdmin).
     */
    public static function isFirstHumanUser(): bool
    {
        try {
            return self::countHumanUsers() === 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Race-safe promotion hook invoked on Shield's `register` event.
     * Promotes the newly created user to `superadmin` if and only if no earlier human user exists.
     *
     * @param object $user Shield User entity
     */
    public static function handleFirstUserPromotion(object $user): bool
    {
        try {
            $userId = (int) ($user->id ?? 0);
            if ($userId <= 0) {
                return false;
            }

            $seedEmail = self::getSeedSuperAdminEmail();
            $email = strtolower(trim((string) ($user->email ?? (method_exists($user, 'getEmail') ? $user->getEmail() : ''))));
            if ($email === $seedEmail) {
                return false;
            }

            $db = \Config\Database::connect();

            // Race-safe check: confirm no earlier non-seed user already exists with a lower ID
            $earlierHuman = $db->table('users u')
                ->select('u.id')
                ->join('auth_identities ai', "ai.user_id = u.id AND ai.type = 'email_password'", 'left')
                ->where('u.deleted_at', null)
                ->where('u.id <', $userId)
                ->groupStart()
                    ->where('ai.secret !=', $seedEmail)
                    ->orWhere('ai.secret IS NULL', null, false)
                ->groupEnd()
                ->limit(1)
                ->get()
                ->getRow();

            if ($earlierHuman !== null) {
                return false;
            }

            // Promote to superadmin and remove default 'user' group
            if (method_exists($user, 'syncGroups')) {
                $user->syncGroups('superadmin');
            } else {
                $db->table('auth_groups_users')->where('user_id', $userId)->delete();
                $db->table('auth_groups_users')->insert([
                    'user_id'    => $userId,
                    'group'      => 'superadmin',
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }

            // Optionally deactivate the default seed superadmin in production if configured
            $disableSeed = filter_var(
                env('DISABLE_SEED_ADMIN_ON_FIRST_USER', false),
                FILTER_VALIDATE_BOOLEAN
            );
            if ($disableSeed) {
                $seedRow = $db->table('auth_identities')
                    ->select('user_id')
                    ->where('type', 'email_password')
                    ->where('secret', $seedEmail)
                    ->get()
                    ->getRow();

                if ($seedRow && (int) $seedRow->user_id !== $userId) {
                    $db->table('users')
                        ->where('id', (int) $seedRow->user_id)
                        ->update(['active' => 0]);
                }
            }

            Audit::log(
                'first_user_superadmin_promotion',
                'auth',
                'First registered human user automatically promoted to SuperAdmin',
                [
                    'user_id'             => $userId,
                    'username'            => $user->username ?? '',
                    'email'               => $email,
                    'seed_admin_disabled' => $disableSeed,
                ],
                $userId
            );

            return true;
        } catch (\Throwable $e) {
            log_message('error', 'UserOnboarding::handleFirstUserPromotion failed: ' . $e->getMessage());
            return false;
        }
    }
}
