<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Tests\Unit;

use OpenEMR\Modules\ClinicalCopilot\Observability\PhiScrubber;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for PhiScrubber.
 *
 * Each test verifies one of the eight PHI patterns, plus recursive array
 * scrubbing, safe passthrough of clean strings, and passthrough of
 * non-string scalar values.
 */
final class PhiScrubberTest extends TestCase
{
    // =========================================================================
    // Pattern: SSN
    // =========================================================================

    public function testScrubSsn(): void
    {
        $input    = 'Patient SSN: 123-45-6789 on file.';
        $expected = 'Patient SSN: [REDACTED_SSN] on file.';
        self::assertSame($expected, PhiScrubber::scrub($input));
    }

    public function testScrubSsnAlone(): void
    {
        self::assertSame('[REDACTED_SSN]', PhiScrubber::scrub('123-45-6789'));
    }

    // =========================================================================
    // Pattern: Phone
    // =========================================================================

    public function testScrubPhoneParenthesisFormat(): void
    {
        self::assertSame(
            'Call [REDACTED_PHONE] to confirm.',
            PhiScrubber::scrub('Call (555) 123-4567 to confirm.'),
        );
    }

    public function testScrubPhoneDotFormat(): void
    {
        self::assertSame('[REDACTED_PHONE]', PhiScrubber::scrub('555.123.4567'));
    }

    public function testScrubPhonePlusOneFormat(): void
    {
        $result = PhiScrubber::scrub('+1 800 555-1212');
        self::assertStringContainsString('[REDACTED_PHONE]', $result);
    }

    // =========================================================================
    // Pattern: Email
    // =========================================================================

    public function testScrubEmail(): void
    {
        $input    = 'Contact patient at john.doe@example.com for follow-up.';
        $expected = 'Contact patient at [REDACTED_EMAIL] for follow-up.';
        self::assertSame($expected, PhiScrubber::scrub($input));
    }

    public function testScrubEmailAlone(): void
    {
        self::assertSame('[REDACTED_EMAIL]', PhiScrubber::scrub('jane_smith@hospital.org'));
    }

    // =========================================================================
    // Pattern: Labeled DOB
    // =========================================================================

    public function testScrubLabeledDob(): void
    {
        self::assertSame(
            'Enrollment: [REDACTED_DOB]',
            PhiScrubber::scrub('Enrollment: dob: 01/15/1980'),
        );
    }

    public function testScrubDateOfBirthLabel(): void
    {
        $result = PhiScrubber::scrub('Date of birth: 1983-12-19');
        self::assertStringContainsString('[REDACTED_DOB]', $result);
    }

    // =========================================================================
    // Pattern: Labeled MRN
    // =========================================================================

    public function testScrubLabeledMrn(): void
    {
        self::assertSame(
            'Record found: [REDACTED_MRN]',
            PhiScrubber::scrub('Record found: MRN: A00042'),
        );
    }

    public function testScrubMedicalRecordNumber(): void
    {
        $result = PhiScrubber::scrub('medical record number: 99-XZ1');
        self::assertStringContainsString('[REDACTED_MRN]', $result);
    }

    // =========================================================================
    // Pattern: Labeled name
    // =========================================================================

    public function testScrubLabeledPatientName(): void
    {
        self::assertSame(
            'Retrieved chart for [REDACTED_NAME]',
            PhiScrubber::scrub('Retrieved chart for patient name: Jane Doe'),
        );
    }

    public function testScrubLabeledName(): void
    {
        $result = PhiScrubber::scrub('name: John A. Smith');
        self::assertStringContainsString('[REDACTED_NAME]', $result);
    }

    // =========================================================================
    // Pattern: Street address
    // =========================================================================

    public function testScrubStreetAddress(): void
    {
        self::assertSame(
            'Mailing: [REDACTED_ADDRESS]',
            PhiScrubber::scrub('Mailing: 123 Main Street'),
        );
    }

    public function testScrubAvenueAddress(): void
    {
        $result = PhiScrubber::scrub('456 Oak Ave');
        self::assertStringContainsString('[REDACTED_ADDRESS]', $result);
    }

    // =========================================================================
    // Pattern: Labeled member / insurance ID
    // =========================================================================

    public function testScrubMemberId(): void
    {
        self::assertSame(
            'Insurance: [REDACTED_MEMBER_ID]',
            PhiScrubber::scrub('Insurance: member_id: XYZ123456'),
        );
    }

    public function testScrubInsuranceId(): void
    {
        $result = PhiScrubber::scrub('insurance id: ABC9876543');
        self::assertStringContainsString('[REDACTED_MEMBER_ID]', $result);
    }

    // =========================================================================
    // Recursive array scrubbing
    // =========================================================================

    public function testScrubFlatArray(): void
    {
        $input = [
            'note'  => 'SSN is 123-45-6789',
            'email' => 'pat@example.com',
            'count' => 5,
        ];

        $result = PhiScrubber::scrub($input);

        self::assertIsArray($result);
        self::assertStringContainsString('[REDACTED_SSN]', $result['note']);
        self::assertSame('[REDACTED_EMAIL]', $result['email']);
        self::assertSame(5, $result['count']);
    }

    public function testScrubNestedArray(): void
    {
        $input = [
            'patient' => [
                'contact' => 'jane@clinic.org',
                'address' => '789 Elm Drive',
            ],
            'latency_ms' => 120,
        ];

        $result = PhiScrubber::scrub($input);

        self::assertIsArray($result);
        self::assertSame('[REDACTED_EMAIL]', $result['patient']['contact']);
        self::assertStringContainsString('[REDACTED_ADDRESS]', $result['patient']['address']);
        self::assertSame(120, $result['latency_ms']);
    }

    // =========================================================================
    // Safe passthrough
    // =========================================================================

    public function testCleanStringPassesThrough(): void
    {
        $clean = 'Latency: 240ms | model: claude-sonnet-4 | use_case: medications';
        self::assertSame($clean, PhiScrubber::scrub($clean));
    }

    public function testNullPassesThrough(): void
    {
        self::assertNull(PhiScrubber::scrub(null));
    }

    public function testIntPassesThrough(): void
    {
        self::assertSame(42, PhiScrubber::scrub(42));
    }

    public function testFloatPassesThrough(): void
    {
        self::assertSame(3.14, PhiScrubber::scrub(3.14));
    }

    public function testBoolPassesThrough(): void
    {
        self::assertTrue(PhiScrubber::scrub(true));
        self::assertFalse(PhiScrubber::scrub(false));
    }

    public function testEmptyStringPassesThrough(): void
    {
        self::assertSame('', PhiScrubber::scrub(''));
    }

    public function testEmptyArrayPassesThrough(): void
    {
        self::assertSame([], PhiScrubber::scrub([]));
    }

    // =========================================================================
    // Multiple PHI in one string
    // =========================================================================

    public function testMultiplePhiInSingleString(): void
    {
        $input  = 'SSN: 987-65-4321 | email: pt@test.com | phone: 555-867-5309';
        $result = PhiScrubber::scrub($input);

        self::assertStringContainsString('[REDACTED_SSN]', $result);
        self::assertStringContainsString('[REDACTED_EMAIL]', $result);
        self::assertStringContainsString('[REDACTED_PHONE]', $result);
        self::assertStringNotContainsString('987-65-4321', $result);
        self::assertStringNotContainsString('pt@test.com', $result);
        self::assertStringNotContainsString('867-5309', $result);
    }
}
