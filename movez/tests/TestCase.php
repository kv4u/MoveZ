<?php

declare(strict_types=1);

namespace Tests;

use LaravelZero\Framework\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Point every tool's folders and the encryption key at a path that doesn't
     * exist, so a test that forgets to configure one can never read or write
     * the developer's real Cursor, Claude Code, Codex… data.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $nowhere = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'movez_test_unconfigured_' . getmypid();
        $tools   = config('movez.tools', []);

        foreach ($tools as $tool => $settings) {
            foreach ($settings as $key => $value) {
                if (is_array($value)) {
                    foreach (array_keys($value) as $os) {
                        config(["movez.tools.{$tool}.{$key}.{$os}" => "{$nowhere}/{$tool}/{$key}"]);
                    }
                }
            }
        }

        config(['movez.key_path' => "{$nowhere}/key", 'movez.token_path' => "{$nowhere}/token"]);
    }
}
