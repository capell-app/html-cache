<?php

declare(strict_types=1);

use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\HtmlCache\Actions\RenderCoalescedHtmlCacheMissAction;
use Capell\HtmlCache\Health\HtmlCacheHealthCheck;
use Capell\HtmlCache\Support\Cache\EdgePurge\EdgePurgePendingQueue;
use Capell\HtmlCache\Support\Cache\EdgePurge\EdgePurgeRateGovernor;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\Cache\PublicFilesNote;
use Capell\HtmlCache\Support\Error\HtmlCacheStaticErrorPageStore;
use Capell\HtmlCache\Support\Maintenance\HtmlCacheStaticMaintenancePageStore;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Rendered HTML served without Laravel (the page cache disk, static exports,
 * static error and maintenance pages) is written only inside
 * PublishPublicArtefactAction. Two mechanical checks hold that:
 *
 * - every write method of those stores requires a PublicArtefactPermit;
 * - in the code that owns those stores, every filesystem write happens in a
 *   function that is handed a permit, or is listed below as a write that is
 *   not rendered HTML (manifests, lock state, metadata), with its reason.
 */
const PUBLIC_ARTEFACT_NON_HTML_WRITES = [
    // Static export receipts and private ownership records, written under the store lock.
    StaticPageArtifactStore::class . '::writeManifest' => 'the public manifest is a JSON receipt, not HTML',
    StaticPageArtifactStore::class . '::writeOwnership' => 'private ownership JSON outside the export root',
    StaticPageArtifactStore::class . '::writeAtomically' => 'the atomic-write primitive behind putHtml and the receipts',
    // The publication guard's own lock state, outside the page cache.
    HtmlCachePublicationGuard::class . '::writeUrlCounters' => 'withdrawal counters beside the lock file',
    HtmlCachePublicationGuard::class . '::rotate' => 'the generation token in the lock file',
    RenderCoalescedHtmlCacheMissAction::class . '::acquire' => 'touches the render lock beside the guard lock file to record its last use',
    // Takes stored pages away: what is moved keeps its name inside a directory that no address reaches, until it is deleted.
    HtmlCacheStore::class . '::setAside' => 'only takes pages away: renames them out of reach before they are deleted, and nothing moves them back',
    // Probes and bookkeeping that never hold rendered HTML.
    PublicFilesNote::class . '::write' => 'a JSON note below storage that names the directories Core deletes after composer remove',
    HtmlCacheHealthCheck::class . '::isPageCacheDiskWritable' => 'a writability probe file, deleted at once',
    EdgePurgePendingQueue::class . '::*' => 'edge purge bookkeeping in the cache store',
    EdgePurgeRateGovernor::class . '::*' => 'edge purge rate state in the cache store',
];

/**
 * Every source file that can reach the page cache or the static export store:
 * all of html-cache, and any other Core or package file that names the page
 * cache disk, the export path or one of the stores.
 *
 * Outcome: a page that was not cleared for everybody never lands where the web server hands it out without asking Laravel.
 *
 * @return list<string>
 */
function publicArtefactWriterSources(): array
{
    $packages = dirname(__DIR__, 3);
    $core = dirname((string) new ReflectionClass(StaticPageArtifactStore::class)->getFileName(), 5);
    $files = [];

    foreach ([...glob($packages . '/*/src', GLOB_ONLYDIR) ?: [], ...glob($core . '/*/src', GLOB_ONLYDIR) ?: []] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getPathname();

            if (str_starts_with($path, $packages . '/html-cache/src/')
                || preg_match('/\'page_cache\'|HtmlCacheStore\b|StaticPageArtifactStore\b|static_artifacts_path|StaticErrorPageStore\b|StaticMaintenancePageStore\b|HtmlCacheFilesystem\b/', (string) file_get_contents($path)) === 1) {
                $files[] = $path;
            }
        }
    }

    sort($files);

    expect($files)->not->toBeEmpty();

    return array_values(array_unique($files));
}

it('requires a publication permit on every write method of a store served without Laravel', function (): void {
    $stores = [HtmlCacheStore::class, StaticPageArtifactStore::class, StaticErrorPageStore::class, StaticMaintenancePageStore::class, HtmlCacheStaticErrorPageStore::class, HtmlCacheStaticMaintenancePageStore::class];
    $unguarded = [];

    foreach ($stores as $store) {
        foreach (new ReflectionClass($store)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (preg_match('/^(put|replace|write|store|save|copy|move)/i', $method->getName()) !== 1) {
                continue;
            }

            $first = $method->getParameters()[0] ?? null;
            $type = $first?->getType();

            if (array_key_exists($method->getDeclaringClass()->getName() . '::' . $method->getName(), PUBLIC_ARTEFACT_NON_HTML_WRITES)) {
                continue;
            }

            if (! $type instanceof ReflectionNamedType || $type->getName() !== PublicArtefactPermit::class) {
                $unguarded[] = $store . '::' . $method->getName();
            }
        }
    }

    expect($unguarded)->toBe([]);
});

it('writes files in the public artefact stores only where a publication permit is in hand', function (): void {
    $parser = (new ParserFactory)->createForHostVersion();
    $writes = ['put', 'replace', 'putHtml', 'putOwnedHtml', 'write', 'writeStream', 'putFile', 'putFileAs', 'append', 'prepend', 'copy', 'move'];
    $functions = ['file_put_contents', 'rename', 'copy', 'fwrite', 'fputs', 'touch', 'symlink', 'link'];
    $unfenced = [];

    foreach (publicArtefactWriterSources() as $path) {
        $ast = $parser->parse((string) file_get_contents($path)) ?? [];
        $traverser = new NodeTraverser(new ParentConnectingVisitor);
        $ast = $traverser->traverse($ast);
        $collector = new class($writes, $functions) extends NodeVisitorAbstract
        {
            /** @var list<Node> */
            public array $calls = [];

            /**
             * @param  list<string>  $writes
             * @param  list<string>  $functions
             */
            public function __construct(private readonly array $writes, private readonly array $functions) {}

            public function enterNode(Node $node): null
            {
                $isWrite = match (true) {
                    // Facade writes reach a filesystem only through File or Storage.
                    $node instanceof StaticCall => $node->class instanceof Name && in_array($node->class->getLast(), ['File', 'Storage'], true)
                        && $node->name instanceof Identifier && in_array($node->name->toString(), $this->writes, true),
                    // Every filesystem write names a path, so an argument-less call such as Carbon's copy() is not one.
                    $node instanceof MethodCall => $node->name instanceof Identifier && in_array($node->name->toString(), $this->writes, true) && $node->args !== []
                        && ! ($node->var instanceof PropertyFetch && $node->var->name instanceof Identifier && in_array($node->var->name->toString(), ['attributes', 'query', 'headers', 'cache'], true)),
                    $node instanceof FuncCall => $node->name instanceof Name && in_array($node->name->toLowerString(), $this->functions, true),
                    default => false,
                };

                if ($isWrite) {
                    $this->calls[] = $node;
                }

                return null;
            }
        };
        new NodeTraverser($collector)->traverse($ast);

        foreach ($collector->calls as $call) {
            $permitted = false;
            $method = null;
            $class = null;

            for ($node = $call->getAttribute('parent'); $node instanceof Node; $node = $node->getAttribute('parent')) {
                if ($node instanceof FunctionLike && ! $permitted) {
                    foreach ($node->getParams() as $param) {
                        if ($param->type instanceof Name && $param->type->getLast() === 'PublicArtefactPermit') {
                            $permitted = true;
                        }
                    }
                }

                if ($node instanceof ClassMethod && $method === null) {
                    $method = $node->name->toString();
                }

                if ($node instanceof ClassLike && $class === null) {
                    $class = $node->name?->toString();
                }
            }

            if ($permitted) {
                continue;
            }

            $namespace = preg_match('/^namespace\s+([^;]+);/m', (string) file_get_contents($path), $matches) === 1 ? $matches[1] : '';
            $owner = $namespace . '\\' . $class . '::' . $method;

            if (! array_key_exists($owner, PUBLIC_ARTEFACT_NON_HTML_WRITES) && ! array_key_exists($namespace . '\\' . $class . '::*', PUBLIC_ARTEFACT_NON_HTML_WRITES)) {
                $unfenced[] = $owner . ' (' . basename($path) . ':' . $call->getStartLine() . ')';
            }
        }
    }

    expect(array_values(array_unique($unfenced)))->toBe([]);
});
