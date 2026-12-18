<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DelegationOutcome::class)]
#[UsesNamespace('phpMyFAQ')]
final class DelegationOutcomeTest extends TestCase
{
    public function testDone(): void
    {
        $outcome = DelegationOutcome::done();

        self::assertTrue($outcome->isDone());
        self::assertFalse($outcome->isRefused());
        self::assertFalse($outcome->isFailed());
    }

    public function testRefused(): void
    {
        $verdict = DelegationVerdict::refused(Refusal::RightNotHeld, 3);
        $outcome = DelegationOutcome::refused($verdict);

        self::assertFalse($outcome->isDone());
        self::assertTrue($outcome->isRefused());
        self::assertFalse($outcome->isFailed());
        self::assertSame($verdict, $outcome->verdict());
    }

    public function testFailed(): void
    {
        $outcome = DelegationOutcome::failed();

        self::assertFalse($outcome->isDone());
        self::assertFalse($outcome->isRefused());
        self::assertTrue($outcome->isFailed());
    }

    public function testAFailedWriteMayHaveWritten(): void
    {
        self::assertTrue(DelegationOutcome::failed()->mayHaveWritten());
    }

    public function testFailedBeforeWriting(): void
    {
        $outcome = DelegationOutcome::failedBeforeWriting();

        self::assertFalse($outcome->isDone());
        self::assertFalse($outcome->isRefused());
        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->mayHaveWritten());
    }

    public function testADoneOperationHasWritten(): void
    {
        self::assertTrue(DelegationOutcome::done()->mayHaveWritten());
    }

    public function testARefusedOperationHasNotWritten(): void
    {
        self::assertFalse(
            DelegationOutcome::refused(DelegationVerdict::refused(Refusal::RightNotHeld, 3))->mayHaveWritten(),
        );
    }

    public function testAFailureBeforeWritingHasNoVerdict(): void
    {
        $this->expectException(\LogicException::class);

        DelegationOutcome::failedBeforeWriting()->verdict();
    }

    public function testAnAllowedVerdictCannotRefuse(): void
    {
        $this->expectException(\LogicException::class);

        DelegationOutcome::refused(DelegationVerdict::allowed());
    }

    public function testADoneOutcomeHasNoVerdict(): void
    {
        $this->expectException(\LogicException::class);

        DelegationOutcome::done()->verdict();
    }
}
