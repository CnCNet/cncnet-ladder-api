<?php

namespace Tests\Unit\Models;

use App\Models\QmQueueSession;
use ReflectionClass;
use Tests\TestCase;

class QmQueueSessionTest extends TestCase
{
    public function test_waits_are_shown_in_readable_form(): void
    {
        $this->assertSame('0s', QmQueueSession::formatWait(0));
        $this->assertSame('45s', QmQueueSession::formatWait(45));
        $this->assertSame('3m 24s', QmQueueSession::formatWait(204));
        $this->assertSame('1h 2m', QmQueueSession::formatWait(3720));
        $this->assertSame('—', QmQueueSession::formatWait(null));
    }

    public function test_every_outcome_exit_type_and_reason_has_a_label(): void
    {
        $outcomes = ['matched', 'gave_up', 'left_quickly', 'matched_elsewhere', 'ai_match', 'removed', 'refused'];
        $this->assertEqualsCanonicalizing($outcomes, array_keys(QmQueueSession::OUTCOME_LABELS));
        $this->assertEqualsCanonicalizing(['quit', 'client_gone'], array_keys(QmQueueSession::EXIT_LABELS));

        $reasons = collect((new ReflectionClass(QmQueueSession::class))->getConstants())
            ->filter(fn ($value, $name) => str_starts_with($name, 'REASON_') && $name !== 'REASON_LABELS')
            ->values()->all();
        $this->assertCount(7, $reasons);
        $this->assertEqualsCanonicalizing($reasons, array_keys(QmQueueSession::REASON_LABELS));
    }
}
