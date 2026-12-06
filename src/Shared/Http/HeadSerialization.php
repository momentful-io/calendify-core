<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpFoundation\Request;

/** Core computes representation validators for HEAD just as GET, without changing host HEAD policy.
 * @implements ProcessorInterface<mixed,mixed>
 */
final readonly class HeadSerialization implements ProcessorInterface
{
    /** @param ProcessorInterface<mixed,mixed> $inner */
    public function __construct(private ProcessorInterface $inner) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $context['request'] ?? null;
        if ($request instanceof Request && $request->isMethod('HEAD')
            && OwnedResources::contains(
                $operation->getClass(),
            )) {
            $context['request'] = clone $request;
            $context['request']->setMethod('GET');
        }

        return $this->inner->process($data, $operation, $uriVariables, $context);
    }
}
