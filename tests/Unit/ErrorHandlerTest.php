<?php

namespace MyBB\Tests\Unit;

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

class ErrorHandlerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        defined('MYBB_ROOT') or define('MYBB_ROOT', realpath(__DIR__ . '/../..') . '/');
        defined('TIME_NOW') or define('TIME_NOW', time());

        require_once MYBB_ROOT . 'inc/class_error.php';
        require_once MYBB_ROOT . 'inc/DbException.php';
    }

    private function createHandler(): \errorHandler
    {
        return new class extends \errorHandler {
            public array $calls = [];

            public function __construct()
            {
                // Do not install the global error and exception handlers.
            }

            public function error(
                $type,
                $message,
                $file = null,
                $line = 0,
                $allow_output = true,
                $trace = null
            ) {
                $reader = \Closure::bind(fn () => $this->exception_chain, $this, \errorHandler::class);

                $this->calls[] = [
                    'type' => $type,
                    'message' => $message,
                    'file' => $file,
                    'line' => $line,
                    'chain' => $reader(),
                ];

                return true;
            }
        };
    }

    private function relative(string $file): string
    {
        return str_replace(MYBB_ROOT, '', $file);
    }

    public function testSingleExceptionHasNoChain(): void
    {
        $handler = $this->createHandler();

        $handler->exception_callback(new \LogicException('cause'));

        $this->assertCount(1, $handler->calls);
        $this->assertSame(MYBB_UNCAUGHT_EXCEPTION, $handler->calls[0]['type']);
        $this->assertSame('LogicException: cause', $handler->calls[0]['message']);
        $this->assertSame('', $handler->calls[0]['chain']);
    }

    public function testChainedExceptionsAreListedOutermostFirst(): void
    {
        $handler = $this->createHandler();

        $inner = new \LogicException('inner cause');
        $innerLine = __LINE__ - 1;
        $middle = new \RuntimeException('middle', 0, $inner);
        $middleLine = __LINE__ - 1;
        $outer = new \DomainException('outer failure', 0, $middle);
        $outerLine = __LINE__ - 1;

        $handler->exception_callback($outer);

        $file = $this->relative(__FILE__);
        $expected = implode("\n", [
            "#0 DomainException: outer failure ({$file}:{$outerLine})",
            "#1 RuntimeException: middle ({$file}:{$middleLine})",
            "#2 LogicException: inner cause ({$file}:{$innerLine})",
        ]);

        $this->assertSame($expected, $handler->calls[0]['chain']);
        $this->assertSame('DomainException: outer failure', $handler->calls[0]['message']);
        $this->assertSame($outerLine, $handler->calls[0]['line']);
    }

    private function renderBrokenTemplate(\Closure $thrower): \Throwable
    {
        $twig = new Environment(new ArrayLoader([
            'broken.twig' => "line one\nline two\n{{ boom() }}\n",
        ]));
        $twig->addFunction(new TwigFunction('boom', $thrower));

        try {
            $twig->render('broken.twig');
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('The template did not throw.');
    }

    public function testTwigExceptionKeepsTemplateLocation(): void
    {
        $handler = $this->createHandler();

        $exception = $this->renderBrokenTemplate(function () {
            throw new \LogicException('inner <b>cause</b>');
        });

        $handler->exception_callback($exception);

        $call = $handler->calls[0];
        $this->assertSame(MYBB_UNCAUGHT_EXCEPTION, $call['type']);
        $this->assertSame('LogicException: inner <b>cause</b>', $call['message']);

        $lines = explode("\n", $call['chain']);
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('#0 Twig\Error\RuntimeError: ', $lines[0]);
        $this->assertStringContainsString('broken.twig', $lines[0]);
        $this->assertStringContainsString('at line 3', $lines[0]);
        $this->assertStringStartsWith('#1 LogicException: inner <b>cause</b> (', $lines[1]);
    }

    public function testDatabaseExceptionInTemplateIsReportedAsSqlError(): void
    {
        $handler = $this->createHandler();

        $exception = $this->renderBrokenTemplate(function () {
            throw new \DbException('no such table', 1146, 'SELECT * FROM missing');
        });

        $handler->exception_callback($exception);

        $call = $handler->calls[0];
        $this->assertSame(MYBB_SQL, $call['type']);
        $this->assertSame('SELECT * FROM missing', $call['message']['query']);
        $this->assertSame('no such table', $call['message']['error']);
        $this->assertStringStartsWith('#0 Twig\Error\RuntimeError: ', $call['chain']);
        $this->assertStringContainsString('#1 DbException: no such table', $call['chain']);
    }

    private function createLoggingHandler(): \errorHandler
    {
        return new class extends \errorHandler {
            public function __construct()
            {
                // Do not install the global error and exception handlers.
            }

            public function error($type, $message, $file = null, $line = 0, $allow_output = true, $trace = null)
            {
                $this->log_error($type, $message, $file, $line, trace: []);

                return true;
            }
        };
    }

    public function testExceptionChainIsLogged(): void
    {
        $handler = $this->createLoggingHandler();
        $handler->errorloglocation = tempnam(sys_get_temp_dir(), 'mybb');

        try {
            $handler->exception_callback(new \RuntimeException('outer', 0, new \LogicException('<?php inner')));
            $handler->exception_callback(new \LogicException('single'));

            $log = file_get_contents($handler->errorloglocation);
        } finally {
            unlink($handler->errorloglocation);
        }

        $this->assertStringContainsString('#1 LogicException: < ?php inner', $log);
        $this->assertSame(1, substr_count($log, '<exception_chain>'));
    }

    public function testChainIsRestoredAfterFailure(): void
    {
        $handler = new class extends \errorHandler {
            public function __construct()
            {
            }

            public function error($type, $message, $file = null, $line = 0, $allow_output = true, $trace = null)
            {
                throw new \RuntimeException('error() failed');
            }

            public function chain(): string
            {
                return $this->exception_chain;
            }
        };

        try {
            $handler->exception_callback(new \RuntimeException('a', 0, new \LogicException('b')));
            $this->fail('Expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('error() failed', $e->getMessage());
        }

        $this->assertSame('', (\Closure::bind(fn () => $this->exception_chain, $handler, \errorHandler::class))());
    }

    public function testSubclassWithOriginalSignaturesStillWorks(): void
    {
        $handler = new class extends \errorHandler {
            public array $seen = [];

            public function __construct()
            {
            }

            public function error($type, $message, $file = null, $line = 0, $allow_output = true, $trace = null)
            {
                $this->seen[] = 'error';

                return parent::error($type, $message, $file, $line, $allow_output, $trace);
            }

            // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- overrides errorHandler's legacy method names
            public function log_error($type, $message, $file, $line, $trace = null)
            {
                $this->seen[] = 'log_error';
            }

            public function email_error($type, $message, $file, $line, $trace = null)
            {
                $this->seen[] = 'email_error';
            }

            public function output_error($type, $message, $file, $line, $trace = null)
            {
                $this->seen[] = 'output_error';
            }
            // phpcs:enable PSR1.Methods.CamelCapsMethodName.NotCamelCaps
        };

        global $mybb;
        $previous = $mybb ?? null;
        $mybb = new \stdClass();
        $mybb->settings = ['errorlogmedium' => 'both'];

        try {
            $handler->errorlogmedium = 'both';
            $handler->exception_callback(new \RuntimeException('outer', 0, new \LogicException('inner')));
        } finally {
            $mybb = $previous;
        }

        $this->assertSame(['error', 'log_error', 'email_error', 'output_error'], $handler->seen);
    }
}
