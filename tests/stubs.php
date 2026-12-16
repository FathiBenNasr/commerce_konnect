<?php
/**
 * The slice of Drupal, Symfony, Guzzle and PSR that these units touch.
 *
 * Declared only when absent, so the same test files run inside a real Drupal
 * test run — where the genuine classes are already loaded — and on a machine
 * that has no Drupal at all.
 *
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Psr\Log {
    if (!\interface_exists(LoggerInterface::class)) {
        interface LoggerInterface
        {
            public function emergency($message, array $context = []): void;
            public function alert($message, array $context = []): void;
            public function critical($message, array $context = []): void;
            public function error($message, array $context = []): void;
            public function warning($message, array $context = []): void;
            public function notice($message, array $context = []): void;
            public function info($message, array $context = []): void;
            public function debug($message, array $context = []): void;
            public function log($level, $message, array $context = []): void;
        }
    }
}

namespace Drupal\commerce_order\Entity {
    if (!\interface_exists(OrderInterface::class)) {
        interface OrderInterface
        {
            public function id();
            public function getOrderNumber();
            public function getTotalPrice();
            public function getCustomerId();
            public function getEmail();
            public function getBillingProfile();
            public function getState();
            public function isPaid();
        }
    }
}

namespace Drupal\Core\Entity {
    if (!\interface_exists(EntityTypeManagerInterface::class)) {
        interface EntityTypeManagerInterface { public function getStorage($entity_type_id); }
    }
}

namespace Drupal\Core\Lock {
    if (!\interface_exists(LockBackendInterface::class)) {
        interface LockBackendInterface
        {
            public function acquire($name, $timeout = 30.0);
            public function wait($name, $delay = 30);
            public function release($name);
        }
    }
}

namespace CommerceGuys\Addressing {
    // Only the two methods this module reads; an address has no phone number.
    if (!\interface_exists(AddressInterface::class)) {
        interface AddressInterface
        {
            public function getGivenName(): ?string;
            public function getFamilyName(): ?string;
        }
    }
}

namespace Drupal\Core\Logger {
    if (!\interface_exists(LoggerChannelInterface::class)) {
        interface LoggerChannelInterface extends \Psr\Log\LoggerInterface {}
    }
}

namespace Drupal\Core\Mail {
    if (!\interface_exists(MailInterface::class)) {
        interface MailInterface
        {
            public function format(array $message);
            public function mail(array $message);
        }
    }
    if (!\interface_exists(MailManagerInterface::class)) {
        interface MailManagerInterface
        {
            public function getInstance(array $options);
        }
    }
}

namespace Drupal\key {
    if (!\interface_exists(KeyRepositoryInterface::class)) {
        interface KeyRepositoryInterface { public function getKey($key_id); }
    }
}

namespace Drupal\Core\Flood {
    if (!\interface_exists(FloodInterface::class)) {
        interface FloodInterface
        {
            public function register($name, $window = 3600, $identifier = NULL);
            public function isAllowed($name, $threshold, $window = 3600, $identifier = NULL);
        }
    }
}

namespace GuzzleHttp {
    if (!\interface_exists(ClientInterface::class)) {
        interface ClientInterface { public function request($method, $uri, array $options = []); }
    }
}

namespace Drupal\Core\Config {
    if (!\interface_exists(ConfigFactoryInterface::class)) {
        interface ConfigFactoryInterface { public function get($name); }
    }
}

namespace Drupal\Core\Controller {
    if (!\class_exists(ControllerBase::class)) {
        abstract class ControllerBase
        {
            public static $account;
            public static $entityTypeManager;
            protected function currentUser() { return self::$account; }
            protected function entityTypeManager() { return self::$entityTypeManager; }
            protected function getLogger($channel) { return new \RecordingLogger(); }
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (!\class_exists(Request::class)) {
        class Request
        {
            public function __construct(private string $content = '', private ?string $ip = '192.0.2.10') {}
            public function getContent() { return $this->content; }
            public function getClientIp() { return $this->ip; }
        }
    }
    if (!\class_exists(JsonResponse::class)) {
        class JsonResponse
        {
            public function __construct(public $data = null, public int $status = 200) {}
            public function getStatusCode(): int { return $this->status; }
        }
    }
}

namespace {
    require_once __DIR__ . '/../src/Service/Narrow.php';
    require_once __DIR__ . '/../src/Service/TypedService.php';
    if (!\class_exists('Drupal')) {
        /** The service container, as a plain registry. */
        class Drupal
        {
            public static array $services = [];
            public static function service($id) { return self::$services[$id]; }
        }
    }

    /** Records what was logged, so the tests can assert on it. */
    class RecordingLogger implements \Psr\Log\LoggerInterface
    {
        public array $lines = [];
        public function emergency($m, array $c = []): void { $this->lines[] = ['emergency', $m, $c]; }
        public function alert($m, array $c = []): void     { $this->lines[] = ['alert', $m, $c]; }
        public function critical($m, array $c = []): void  { $this->lines[] = ['critical', $m, $c]; }
        public function error($m, array $c = []): void     { $this->lines[] = ['error', $m, $c]; }
        public function warning($m, array $c = []): void   { $this->lines[] = ['warning', $m, $c]; }
        public function notice($m, array $c = []): void    { $this->lines[] = ['notice', $m, $c]; }
        public function info($m, array $c = []): void      { $this->lines[] = ['info', $m, $c]; }
        public function debug($m, array $c = []): void     { $this->lines[] = ['debug', $m, $c]; }
        public function log($l, $m, array $c = []): void   { $this->lines[] = [$l, $m, $c]; }
    }

    /** A configuration factory whose every setting is unset. */
    class NullConfigFactory implements \Drupal\Core\Config\ConfigFactoryInterface
    {
        public function get($name)
        {
            return new class { public function get($key = '') { return null; } };
        }
    }

    /** A Commerce price: a decimal string and a currency code. */
    class StubPrice
    {
        public function __construct(private string $number, private string $currency) {}
        public function getNumber(): string { return $this->number; }
        public function getCurrencyCode(): string { return $this->currency; }
    }

    /** An order with a billing address, owned by $customer. */
    class StubOrder implements \Drupal\commerce_order\Entity\OrderInterface
    {
        public function __construct(
            private int|string $id,
            private string $number,
            private string $total,
            private int $customer = 7,
            private string $currency = 'TND',
            private string $state = 'draft',
            private bool $paid = false,
        ) {}
        public function getState()
        {
            return new class ($this->state) {
                public function __construct(private string $s) {}
                public function getId(): string { return $this->s; }
            };
        }
        public function isPaid() { return $this->paid; }
        public function id() { return $this->id; }
        public function getOrderNumber() { return $this->number; }
        public function getTotalPrice() { return new \StubPrice($this->total, $this->currency); }
        public function getCustomerId() { return $this->customer; }
        public function getEmail() { return 'client@example.tn'; }
        public function getBillingProfile()
        {
            $address = new class implements \CommerceGuys\Addressing\AddressInterface {
                public function getGivenName(): ?string { return 'A'; }
                public function getFamilyName(): ?string { return 'B'; }
            };
            return new class ($address) {
                public function __construct(private object $a) {}
                public function hasField($f): bool { return false; }
                public function get($f) { $a = $this->a; return new class ($a) {
                    public function __construct(private object $a) {}
                    public function first() { return $this->a; }
                }; }
            };
        }
    }

    /** The current user. */
    class StubAccount
    {
        public function __construct(private int $uid) {}
        public function id() { return $this->uid; }
        public function isAnonymous(): bool { return $this->uid === 0; }
    }

    /** An entity type manager whose order storage holds $orders. */
    class StubEntityTypeManager
    {
        public function __construct(private array $orders) {}
        public function getStorage($type)
        {
            return new class ($this->orders) {
                public function __construct(private array $orders) {}
                public function loadByProperties(array $p): array
                {
                    return \array_values(\array_filter($this->orders, static function ($o) use ($p) {
                        return (!isset($p['order_id']) || $o->id() === $p['order_id'])
                            && (!isset($p['order_number']) || $o->getOrderNumber() === $p['order_number']);
                    }));
                }
            };
        }
    }

    /** A key repository holding fixed keys. */
    class StubKeyRepository implements \Drupal\key\KeyRepositoryInterface
    {
        public function __construct(private array $keys = []) {}
        public function getKey($id)
        {
            if (!\array_key_exists($id, $this->keys)) { return null; }
            return new class ($this->keys[$id]) {
                public function __construct(private string $v) {}
                public function getKeyValue() { return $this->v; }
            };
        }
    }

    /** An HTTP client that records each request and answers with $answer. */
    class RecordingHttpClient implements \GuzzleHttp\ClientInterface
    {
        public array $requests = [];
        public function __construct(private array $answer = []) {}
        public function request($method, $url, array $options = [])
        {
            $this->requests[] = [$method, $url, $options];
            $body = \json_encode($this->answer);
            return new class ($body) {
                public function __construct(private string $b) {}
                public function getBody() { return $this->b; }
            };
        }
    }
}
