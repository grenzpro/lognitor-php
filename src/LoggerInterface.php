<?php
declare(strict_types=1);
namespace Lognitor;

/**
 * PSR-3's LoggerInterface when psr/log is installed (Laravel and Symfony bring it), so that PsrLogger
 * works wherever that is asked for. Without it the same methods, as the SDK doesn't require psr/log.
 */
if (interface_exists(\Psr\Log\LoggerInterface::class)) {
    interface LoggerInterface extends \Psr\Log\LoggerInterface
    {
    }
} else {
    interface LoggerInterface
    {
        /** @param mixed[] $context */
        public function emergency(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function alert(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function critical(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function error(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function warning(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function notice(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function info(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function debug(string|\Stringable $message, array $context = []): void;
        /** @param mixed[] $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void;
    }
}
