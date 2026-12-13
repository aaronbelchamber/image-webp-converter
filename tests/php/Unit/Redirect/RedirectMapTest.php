<?php

namespace IWC\Tests\Unit\Redirect;

use Brain\Monkey\Functions;
use IWC\Tests\Unit\WpdbTestCase;

/**
 * @covers IWC_Redirect
 * @covers IWC_Logger::log_miss
 */
final class RedirectMapTest extends WpdbTestCase {
    private string $uploadsBasedir;
    /** @var array<string,mixed> */
    private array $options = [];

    protected function setUp(): void {
        parent::setUp();

        $this->uploadsBasedir = sys_get_temp_dir() . '/iwc-redirect-' . uniqid('', true);
        mkdir($this->uploadsBasedir, 0777, true);

        Functions\when('wp_get_upload_dir')->justReturn([
            'basedir' => $this->uploadsBasedir,
            'baseurl' => 'https://example.test/wp-content/uploads',
        ]);
        Functions\when('home_url')->alias(fn($path = '') => 'https://example.test' . $path);
        Functions\when('wp_unslash')->alias(fn($v) => $v);
        Functions\when('is_404')->justReturn(true);

        $this->options = [
            IWC_OPTION_MODE => \IWC_Sidecar::MODE_REPLACE,
            IWC_OPTION_REDIRECT_MAP => true,
        ];
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return array_key_exists($name, $this->options) ? $this->options[$name] : $default;
        });
        Functions\when('update_option')->alias(function ($name, $value) {
            $this->options[$name] = $value;
            return true;
        });
    }

    private function request(string $relativeUri): void {
        $_SERVER['REQUEST_URI'] = '/wp-content/uploads/' . $relativeUri;
    }

    private function seedLogRow(array $overrides = []): int {
        $defaults = [
            'attachment_id' => 1,
            'original_path' => $this->uploadsBasedir . '/2024/05/photo.jpg',
            'old_files_json' => wp_json_encode([$this->uploadsBasedir . '/2024/05/photo.jpg']),
            'new_path' => $this->uploadsBasedir . '/2024/05/photo.webp',
            'bucket' => 'unreferenced',
            'status' => 'trashed',
            'bytes_before' => 0,
            'bytes_after' => 0,
            'started_at' => time(),
            'completed_at' => time(),
        ];
        $row = array_merge($defaults, $overrides);
        $columns = array_keys($row);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $this->wpdb->seed_prepared(
            "INSERT INTO wp_iwc_conversion_log (" . implode(',', $columns) . ") VALUES ($placeholders)",
            array_values($row)
        );
        return (int) $this->wpdb->get_var('SELECT last_insert_rowid()');
    }

    public function test_redirects_full_size_original_to_new_webp(): void {
        $this->seedLogRow();
        $this->request('2024/05/photo.jpg');

        $redirect = $this->captureRedirect();

        $this->assertSame('https://example.test/wp-content/uploads/2024/05/photo.webp', $redirect['url']);
        $this->assertSame(301, $redirect['status']);
    }

    public function test_redirects_a_thumbnail_size_to_the_full_size_webp_fallback(): void {
        $this->seedLogRow([
            'old_files_json' => wp_json_encode([
                $this->uploadsBasedir . '/2024/05/photo.jpg',
                $this->uploadsBasedir . '/2024/05/photo-300x200.jpg',
            ]),
        ]);
        $this->request('2024/05/photo-300x200.jpg');

        $redirect = $this->captureRedirect();

        $this->assertSame('https://example.test/wp-content/uploads/2024/05/photo.webp', $redirect['url']);
    }

    public function test_does_not_redirect_when_mode_is_sidecar(): void {
        $this->options[IWC_OPTION_MODE] = \IWC_Sidecar::MODE_SIDECAR;
        $this->seedLogRow();
        $this->request('2024/05/photo.jpg');

        Functions\expect('wp_safe_redirect')->never();
        \IWC_Redirect::maybe_redirect();
        $this->assertSame([], \IWC_Logger::get_redirect_misses());
    }

    public function test_does_not_redirect_when_toggle_is_off(): void {
        $this->options[IWC_OPTION_REDIRECT_MAP] = false;
        $this->seedLogRow();
        $this->request('2024/05/photo.jpg');

        Functions\expect('wp_safe_redirect')->never();
        \IWC_Redirect::maybe_redirect();
        $this->assertSame([], \IWC_Logger::get_redirect_misses());
    }

    public function test_logs_an_unmatched_404_instead_of_redirecting(): void {
        $this->request('2024/05/never-converted.jpg');

        Functions\expect('wp_safe_redirect')->never();
        \IWC_Redirect::maybe_redirect();

        $misses = \IWC_Logger::get_redirect_misses();
        $this->assertCount(1, $misses);
        $this->assertSame('https://example.test/wp-content/uploads/2024/05/never-converted.jpg', $misses[0]['url']);
    }

    public function test_ignores_non_404_requests(): void {
        Functions\when('is_404')->justReturn(false);
        $this->seedLogRow();
        $this->request('2024/05/photo.jpg');

        Functions\expect('wp_safe_redirect')->never();
        \IWC_Redirect::maybe_redirect();
        $this->assertSame([], \IWC_Logger::get_redirect_misses());
    }

    public function test_redirects_when_stored_path_has_windows_backslashes(): void {
        $windowsPath = str_replace('/', '\\', $this->uploadsBasedir . '/2024/05/winphoto.jpg');
        $this->seedLogRow([
            'original_path' => $windowsPath,
            'new_path' => $this->uploadsBasedir . '/2024/05/winphoto.webp',
        ]);
        $this->request('2024/05/winphoto.jpg');

        $redirect = $this->captureRedirect();

        $this->assertSame('https://example.test/wp-content/uploads/2024/05/winphoto.webp', $redirect['url']);
        $this->assertSame(301, $redirect['status']);
    }

    /** Runs maybe_redirect(), returns the arguments wp_safe_redirect() was called with, before the code reaches exit. */
    private function captureRedirect(): array {
        $captured = [];
        Functions\when('wp_safe_redirect')->alias(function ($url, $status = 302) use (&$captured) {
            $captured = ['url' => $url, 'status' => $status];
            throw new \RuntimeException('redirect-issued');
        });

        try {
            \IWC_Redirect::maybe_redirect();
            $this->fail('Expected maybe_redirect() to issue a redirect.');
        } catch (\RuntimeException $e) {
            $this->assertSame('redirect-issued', $e->getMessage());
        }

        return $captured;
    }
}
