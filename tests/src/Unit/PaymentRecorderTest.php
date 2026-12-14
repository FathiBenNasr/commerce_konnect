<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Service/PaymentRecorder.php';

use Drupal\commerce_konnect\Service\PaymentRecorder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use PHPUnit\Framework\TestCase;

/**
 * K1 (review of 2026-12-14): a completed payment is recorded once, even when
 * the customer's return and Konnect's webhook arrive at the same time.
 *
 * @group commerce_konnect
 */
final class PaymentRecorderTest extends TestCase
{
    /** Ordered trace of lock and storage calls, shared by the fakes. */
    private array $trace = [];

    /** Payments saved so far: [order_id, remote_id]. */
    private array $saved = [];

    private function storage(bool $failOnSave = false): EntityTypeManagerInterface
    {
        $test = $this;
        return new class ($test, $failOnSave) implements EntityTypeManagerInterface {
            public function __construct(private object $t, private bool $fail) {}
            public function getStorage($type)
            {
                $t = $this->t; $fail = $this->fail;
                return new class ($t, $fail) {
                    public function __construct(private object $t, private bool $fail) {}
                    public function loadByProperties(array $p): array
                    {
                        $this->t->log('load');
                        return \array_values(\array_filter($this->t->saved(), static fn ($s) =>
                            $s === [$p['order_id'], $p['remote_id']]));
                    }
                    public function create(array $v)
                    {
                        $this->t->log('create');
                        $t = $this->t; $fail = $this->fail;
                        return new class ($t, $v, $fail) {
                            public function __construct(private object $t, private array $v, private bool $fail) {}
                            public function save(): void
                            {
                                if ($this->fail) { throw new \RuntimeException('database down'); }
                                $this->t->log('save');
                                $this->t->store([$this->v['order_id'], $this->v['remote_id']]);
                            }
                            public function id() { return 1; }
                        };
                    }
                };
            }
        };
    }

    /** A lock backend; $busy = number of acquire() calls that fail first. */
    private function lock(int $busy = 0, ?\Closure $duringWait = null): LockBackendInterface
    {
        $test = $this;
        return new class ($test, $busy, $duringWait) implements LockBackendInterface {
            public function __construct(private object $t, private int $busy, private ?\Closure $w) {}
            public function acquire($name, $timeout = 30.0)
            {
                $this->t->log('acquire:' . $name);
                return $this->busy-- <= 0;
            }
            public function wait($name, $delay = 30)
            {
                $this->t->log('wait');
                if ($this->w) { ($this->w)(); }
                return false;
            }
            public function release($name) { $this->t->log('release:' . $name); }
        };
    }

    public function log(string $e): void { $this->trace[] = $e; }
    public function saved(): array { return $this->saved; }
    public function store(array $s): void { $this->saved[] = $s; }

    private function record(PaymentRecorder $r): ?object
    {
        return $r->recordCompleted(new \StubOrder(12, 'GTH-1001', '100.000'), 'ABCDEFGHIJKLMNOPQRSTUVWX', 'konnect', 1_797_000_000);
    }

    /** Check and save happen inside one lock, in that order. */
    public function testCheckAndSaveAreHeldUnderTheOrderLock(): void
    {
        self::assertNotNull($this->record(new PaymentRecorder($this->storage(), $this->lock())));
        self::assertSame([
            'acquire:commerce_konnect:order:12', 'load', 'create', 'save',
            'release:commerce_konnect:order:12',
        ], $this->trace);
    }

    /** Return then webhook: the second records nothing. */
    public function testTheSecondCallRecordsNothing(): void
    {
        $r = new PaymentRecorder($this->storage(), $this->lock());
        self::assertNotNull($this->record($r));
        self::assertNull($this->record($r));
        self::assertCount(1, $this->saved);
    }

    /** The webhook holds the lock and saves while the return waits: one payment. */
    public function testAConcurrentRequestThatWinsTheLockIsNotDuplicated(): void
    {
        $other = function (): void { $this->store([12, 'ABCDEFGHIJKLMNOPQRSTUVWX']); };
        $r = new PaymentRecorder($this->storage(), $this->lock(1, $other));
        self::assertNull($this->record($r));
        self::assertCount(1, $this->saved, 'payment recorded twice');
        self::assertFalse(\in_array('create', $this->trace, true), 'created while another request held the order');
    }

    /** A lock that never frees up refuses rather than records blind. */
    public function testABusyLockRefuses(): void
    {
        $r = new PaymentRecorder($this->storage(), $this->lock(99));
        $thrown = false;
        try { $this->record($r); } catch (\RuntimeException) { $thrown = true; }
        self::assertTrue($thrown, 'recorded without the lock');
        self::assertCount(0, $this->saved);
    }

    /** A failing save still releases the lock. */
    public function testTheLockIsReleasedOnError(): void
    {
        $r = new PaymentRecorder($this->storage(true), $this->lock());
        try { $this->record($r); } catch (\RuntimeException) {}
        self::assertSame('release:commerce_konnect:order:12', \end($this->trace));
    }
}
