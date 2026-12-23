<?php

namespace Tests\Concerns;

/**
 * Trait for seeding user-related entities in tests.
 *
 * Methods are designed to be called via $this->seedUser() from test classes.
 * Can accept either an overrides array or a single email string for backward compatibility.
 * Override array can be used to customize the seeded user.
 * Can also seed a user with a specific password reset token raw value and expiry.
 */
trait SeedsUsers
{
    /**
     * Seed a user into the database.
     *
     * @param array|string $overrides Either an array of override values, or a single email string
     * @param string       $rawToken  Optional raw token for password reset (stored as sha256 digest)
     *
     * @return int The user ID
     */
    protected function seedUser($overrides = [], string $rawToken = ''): int
    {
        // Backward compatibility: if a single string is passed, treat it as user_email
        if (is_string($overrides) && $rawToken === '') {
            $defaults = [
                'user_name'          => 'Test User',
                'user_email'         => $overrides,
                'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
                'user_psalt'         => bin2hex(random_bytes(10)),
                'user_type'          => 1,
                'user_active'        => 1,
                'user_date_created'  => date('Y-m-d H:i:s'),
                'user_date_modified' => date('Y-m-d H:i:s'),
            ];

            $userId = $this->databaseInsert('ip_users', $defaults);

            return $userId;
        }

        // Normal path: $overrides is an array
        $defaults = [
            'user_name'          => 'Test User',
            'user_email'         => 'test-' . bin2hex(random_bytes(3)) . '@test.local',
            'user_password'      => password_hash('secret', PASSWORD_DEFAULT),
            'user_psalt'         => bin2hex(random_bytes(10)),
            'user_type'          => 1,
            'user_active'        => 1,
            'user_date_created'  => date('Y-m-d H:i:s'),
            'user_date_modified' => date('Y-m-d H:i:s'),
        ];

        $merged = array_merge($defaults, (array) $overrides);

        $userId = $this->databaseInsert('ip_users', $merged);

        // Set the password reset token if provided
        if ($rawToken !== '') {
            $this->databaseInsert('ip_user_password_resets', [
                'user_id'    => $userId,
                'token'      => hash('sha256', $rawToken),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return $userId;
    }

    /**
     * Seed a user with a reset token.
     *
     * @param string      $storedTokenColumnValue The stored token value (raw, will be hashed)
     * @param string|null $expiry                 Expiry date/time for the reset token, or null for no expiry
     *
     * @return int The user ID
     */
    protected function seedUserWithResetToken(string $storedTokenColumnValue, ?string $expiry = null): int
    {
        $userId = $this->seedUser(['user_passwordreset_token' => $storedTokenColumnValue], '');

        $this->databaseInsert('ip_users', [
            'user_id'                         => $userId,
            'user_psalt'                      => bin2hex(random_bytes(10)),
            'user_password'                   => password_hash('OriginalPass123!', PASSWORD_DEFAULT),
            'user_type'                       => 1,
            'user_active'                     => 1,
            'user_passwordreset_token_expiry' => $expiry,
            'user_date_created'               => date('Y-m-d H:i:s'),
            'user_date_modified'              => date('Y-m-d H:i:s'),
        ]);

        return $userId;
    }
}
