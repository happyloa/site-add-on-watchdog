<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/FakeOptionsTable.php';

use Brain\Monkey;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

if (! defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/.config/');
}

abstract class TestCase extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Brain\Monkey\Functions\when('wp_generate_uuid4')->alias(
            static fn (): string => '12345678-1234-4123-8123-123456789abc'
        );

        Brain\Monkey\Functions\when('wp_parse_url')->alias(
            static fn (string $url, int $component = -1) => parse_url($url, $component)
        );
        Brain\Monkey\Functions\when('wp_strip_all_tags')->alias(
            static fn (string $text): string => preg_replace('/<[^>]*>/', '', $text) ?? ''
        );
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }
}
