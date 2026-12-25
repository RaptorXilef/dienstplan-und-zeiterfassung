<?php

declare(strict_types=1);

namespace App\Tests\PHPStan;

use App\Reporting\Infrastructure\Pdf\PdfDocumentRendererInterface;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use ShipMonk\PHPStan\DeadCode\Graph\ClassMemberUsage;
use ShipMonk\PHPStan\DeadCode\Provider\MemberUsageProvider;
use ShipMonk\PHPStan\DeadCode\Provider\TemplateViewDataTraverser;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Extends shipmonk/dead-code-detector's Twig traversal for:
 * 1) Return types of TwigFunction/TwigFilter callables (including PHP 8.1 first-class callables),
 *    so Twig-accessed DTOs such as AppShellNavigation, IdleTimeoutViewContext, and BrandLogoContext
 *    are recognized automatically without manual ignore lists.
 * 2) Context arrays passed to PdfDocumentRendererInterface::renderTemplate(),
 *    so PDF Twig ViewModels are traversed just like AbstractController::render().
 */
final readonly class TwigAndPdfTemplateUsageProvider implements MemberUsageProvider
{
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private TemplateViewDataTraverser $traverser,
    ) {
    }

    /**
     * @return list<ClassMemberUsage>
     */
    public function getUsages(Node $node, Scope $scope): array
    {
        if ($node instanceof New_) {
            return $this->getUsagesFromTwigExtensionCallable($node, $scope);
        }

        if ($node instanceof MethodCall) {
            return $this->getUsagesFromPdfRenderTemplate($node, $scope);
        }

        return [];
    }

    /**
     * @return list<ClassMemberUsage>
     */
    private function getUsagesFromTwigExtensionCallable(New_ $node, Scope $scope): array
    {
        if (!$node->class instanceof Name) {
            return [];
        }

        if (!in_array($node->class->toString(), [
            TwigFilter::class,
            TwigFunction::class,
            TwigTest::class,
        ], true)) {
            return [];
        }

        $callableArg = $this->findArgument(array_values($node->getArgs()), 'callable', 1);
        if ($callableArg === null) {
            return [];
        }

        $callableType = $scope->getType($callableArg->value);
        if (!$callableType->isCallable()->yes()) {
            return [];
        }

        $referencedClasses = [];
        foreach ($callableType->getCallableParametersAcceptors($scope) as $acceptor) {
            foreach ($acceptor->getReturnType()->getReferencedClasses() as $className) {
                $referencedClasses[$className] = $className;
            }
        }

        if ($referencedClasses === []) {
            return [];
        }

        return $this->traverser->getUsages(
            array_values($referencedClasses),
            $this->buildRootContext($node, $scope),
            $this,
        );
    }

    /**
     * @return list<ClassMemberUsage>
     */
    private function getUsagesFromPdfRenderTemplate(MethodCall $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || strtolower($node->name->toString()) !== 'rendertemplate') {
            return [];
        }

        $callerType = $scope->getType($node->var);
        if (!$callerType->isObject()->yes()) {
            return [];
        }

        $isPdfRenderer = false;
        foreach ($callerType->getObjectClassNames() as $className) {
            if (
                $this->reflectionProvider->hasClass($className)
                && $this->reflectionProvider->getClass($className)->is(PdfDocumentRendererInterface::class)
            ) {
                $isPdfRenderer = true;
                break;
            }
        }

        if (!$isPdfRenderer) {
            return [];
        }

        $contextArg = $this->findArgument(array_values($node->getArgs()), 'context', 1);
        if ($contextArg === null) {
            return [];
        }

        $referencedClasses = $scope->getType($contextArg->value)->getReferencedClasses();
        if ($referencedClasses === []) {
            return [];
        }

        return $this->traverser->getUsages(
            $referencedClasses,
            $this->buildRootContext($node, $scope),
            $this,
        );
    }

    /**
     * @param list<Arg> $args
     */
    private function findArgument(array $args, string $name, int $positionalIndex): ?Arg
    {
        foreach ($args as $arg) {
            if ($arg->name !== null && $arg->name->toString() === $name) {
                return $arg;
            }
        }

        return $args[$positionalIndex] ?? null;
    }

    /**
     * @return non-empty-string
     */
    private function buildRootContext(Node $node, Scope $scope): string
    {
        $functionName = $scope->getFunctionName();
        if (!$scope->isInClass() || $functionName === null) {
            return 'twig-template';
        }

        return sprintf('%s::%s(%d)', $scope->getClassReflection()->getName(), $functionName, $node->getStartLine());
    }
}
