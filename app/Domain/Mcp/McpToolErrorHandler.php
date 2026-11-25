<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use Error;
use LogicException;
use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Exception\ToolCallException;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * The SDK only shows a tool's own message to the AI client for ToolCallException; every other
 * exception becomes a bare "Error while executing tool", so the client cannot tell what to fix.
 * Grupizo tools signal business and validation problems with LogicException (Domain/
 * InvalidArgument) and plain RuntimeException, all with safe Portuguese messages: pass those on.
 * Subclasses such as PDOException may carry internals and stay generic.
 */
final class McpToolErrorHandler implements ReferenceHandlerInterface
{
    private readonly ReferenceHandler $inner;

    public function __construct()
    {
        $this->inner = new ReferenceHandler();
    }

    public function handle(ElementReference $reference, array $arguments): mixed
    {
        try {
            return $this->inner->handle($reference, $arguments);
        } catch (ToolCallException $exception) { // @phpstan-ignore catch.neverThrown (tool handlers throw without @throws tags)
            throw $exception;
        } catch (LogicException $exception) {
            throw new ToolCallException(self::safeMessage($exception), 0, $exception);
        } catch (RuntimeException $exception) { // @phpstan-ignore catch.neverThrown (tool handlers throw without @throws tags)
            if ($exception::class !== RuntimeException::class) {
                throw $exception;
            }
            throw new ToolCallException(self::safeMessage($exception), 0, $exception);
        }
    }

    private static function safeMessage(Throwable $exception): string
    {
        $message = trim(preg_replace('/[\p{C}]+/u', ' ', $exception->getMessage()) ?? '');
        return $message !== '' ? mb_substr($message, 0, 500) : 'A operação não pôde ser concluída.';
    }
}
