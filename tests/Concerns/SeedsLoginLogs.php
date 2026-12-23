<?php

namespace Tests\Concerns;

/**
 * Trait for seeding login log related entities in tests.
 *
 * Methods are designed to be called via $this->seedLoginLog() from test classes.
 * Override array can be used to customize the seeded login log.
 */
trait SeedsLoginLogs
{
    /**
     * Seed a login log into the database.
     *
     * @param array $overrides Additional/override values for the login log
     * @return int The login log ID
     */
    protected function seedLoginLog(array $overrides = []): int
    {
        $defaults = [
            'user_id'           => 1,
            'login_ip'          => '127.0.0.1',
            'login_datetime'    => date('Y-m-d H:i:s'),
            'login_status'      => 'success',
            'user_agent'        => 'Test Agent',
        ];

        $merged = array_merge($defaults, $overrides);

        return $this->databaseInsert('ip_login_logs', $merged);
    }
}
