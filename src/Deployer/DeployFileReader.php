<?php declare(strict_types=1);

namespace Magesync\Deployer;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Reads the hosts of a Deployer deploy.php without running it: deploy.php is PHP from the repository, and running it
 * would run whatever code it contains. Only literal values are read, as in:
 *
 *     host('production')->set('hostname', 'shop.hypernode.io')->set('remote_user', 'app')->set('deploy_path', '~/shop');
 *     host('staging')->setHostname('...')->setRemoteUser('app')->setDeployPath('~/staging');
 *     set('deploy_path', '~/shop');   // default for all hosts
 */
final class DeployFileReader
{
    private const SETTERS = [
        'sethostname' => 'hostname',
        'setremoteuser' => 'remote_user',
        'setdeploypath' => 'deploy_path',
        'setport' => 'port',
    ];
    private const KEYS = ['hostname', 'remote_user', 'deploy_path', 'port'];

    /**
     * A setting with a computed value (a variable, getenv(), ...) cannot be read; it is listed in "computed", and the
     * host should not be used, since its real value is unknown.
     *
     * @return array<string, array{hostname: ?string, remote_user: ?string, deploy_path: ?string, port: ?int, computed: string[]}>
     */
    public function read(string $file): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $statements = $parser->parse((string) file_get_contents($file)) ?? [];
        $finder = new NodeFinder();
        $methodCalls = $finder->findInstanceOf($statements, MethodCall::class);

        // Nodes that are the start of a method chain, such as host('x') in host('x')->set(...)
        $chained = [];
        foreach ($methodCalls as $call) {
            $chained[spl_object_id($call->var)] = true;
        }

        $defaults = [];
        $computedDefaults = [];
        foreach ($finder->findInstanceOf($statements, FuncCall::class) as $call) {
            if ($this->isFunction($call, 'set') && !isset($chained[spl_object_id($call)])
                && ($key = $this->string($call->args[0] ?? null)) !== null && in_array($key, self::KEYS, true)) {
                $defaults[$key] = $this->value($call->args[1] ?? null);
                if ($defaults[$key] === null) {
                    $computedDefaults[] = $key;
                }
            }
        }

        $hosts = [];
        foreach ($methodCalls as $call) {
            // Read each chain once, from its outermost call
            if (!isset($chained[spl_object_id($call)])) {
                $this->readChain($call, $hosts);
            }
        }

        $result = [];
        foreach ($hosts as $alias => $host) {
            $computed = $host['computed'] ?? [];
            foreach (self::KEYS as $key) {
                $result[$alias][$key] = $host[$key] ?? $defaults[$key] ?? null;
                if (!isset($host[$key]) && !in_array($key, $computed, true) && in_array($key, $computedDefaults, true)) {
                    $computed[] = $key;
                }
            }
            // Deployer uses the alias as hostname when none is set
            if ($result[$alias]['hostname'] === null && !in_array('hostname', $computed, true)) {
                $result[$alias]['hostname'] = $alias;
            }
            $result[$alias]['computed'] = $computed;
        }

        return $result;
    }

    private function readChain(MethodCall $outer, array &$hosts): void
    {
        $settings = [];
        $computed = [];
        $node = $outer;

        // The chain is read from the last call backwards, so the first value seen for a key is the one that counts
        while ($node instanceof MethodCall) {
            $method = $node->name instanceof Node\Identifier ? strtolower($node->name->toString()) : null;
            $key = null;
            $value = null;

            if ($method === 'set' && ($name = $this->string($node->args[0] ?? null)) !== null && in_array($name, self::KEYS, true)) {
                [$key, $value] = [$name, $this->value($node->args[1] ?? null)];
            } elseif ($method !== null && isset(self::SETTERS[$method])) {
                [$key, $value] = [self::SETTERS[$method], $this->value($node->args[0] ?? null)];
            }

            if ($key !== null && !array_key_exists($key, $settings) && !in_array($key, $computed, true)) {
                $value === null ? $computed[] = $key : $settings[$key] = $value;
            }

            $node = $node->var;
        }

        if ($node instanceof FuncCall && $this->isFunction($node, 'host')) {
            foreach ($node->args as $arg) {
                if (($alias = $this->string($arg)) !== null) {
                    $hosts[$alias] = $settings + ['computed' => $computed] + ($hosts[$alias] ?? []);
                }
            }
        }
    }


    private function isFunction(FuncCall $call, string $name): bool
    {
        if (!$call->name instanceof Name) {
            return false;
        }

        $called = strtolower($call->name->toString());

        return $called === $name || str_ends_with($called, '\\' . $name);
    }

    private function string(mixed $arg): ?string
    {
        return $arg instanceof Node\Arg && $arg->value instanceof String_ ? $arg->value->value : null;
    }

    private function value(mixed $arg): string|int|null
    {
        if (!$arg instanceof Node\Arg) {
            return null;
        }

        return match (true) {
            $arg->value instanceof String_ => $arg->value->value,
            $arg->value instanceof Int_ => $arg->value->value,
            default => null,
        };
    }
}
