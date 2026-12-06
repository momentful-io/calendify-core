<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Http\Documentation;

use ApiPlatform\OpenApi\Model\Operation;
use LogicException;

/** Applies the building blocks that a resource operation declares in extraProperties['documentation']. @internal */
final readonly class OperationDocumentation
{
    public function __construct(private OperationCatalog $catalog) {}

    /**
     * Apply the problem responses and the declared building blocks in a fixed order.
     *
     * @param array<string,mixed> $declaration extraProperties['documentation'] of the resource operation
     */
    public function apply(Operation $operation, array $declaration): Operation
    {
        $operation = $this->catalog->problems($operation);
        foreach ($this->steps() as $block => $step) {
            if (isset($declaration[$block])) {
                $operation = $step($operation, $declaration[$block]);
            }
        }

        return $operation;
    }

    /** @return array<string,callable(Operation,mixed):Operation> */
    private function steps(): array
    {
        return [
            'security' => fn(Operation $o, mixed $v): Operation => $o->withSecurity($this->catalog->security($this->name($v))),
            'parameters' => function (Operation $o, mixed $v): Operation {
                foreach ((array) $v as $set) {
                    foreach ($this->catalog->parameters($this->name($set)) as $parameter) {
                        $o = $o->withParameter($parameter);
                    }
                }

                return $o;
            },
            'precondition' => fn(Operation $o, mixed $v): Operation => $o->withParameter($this->catalog->precondition($this->name($v))),
            'summary' => fn(Operation $o, mixed $v): Operation => $o->withSummary($this->catalog->text($this->name($v))),
            'description' => fn(Operation $o, mixed $v): Operation => $o->withDescription($this->catalog->text($this->name($v))),
            'append' => fn(Operation $o, mixed $v): Operation => $o->withDescription(
                ($o->getDescription() ?? '') . ' ' . $this->catalog->text($this->name($v)),
            ),
            'response' => fn(Operation $o, mixed $v): Operation => $o->withResponse(200, $this->catalog->response($this->name($v))),
            'location' => fn(Operation $o, mixed $v): Operation => $this->catalog->location($o, $this->name($v)),
            'example' => fn(Operation $o, mixed $v): Operation => WorkflowExamples::apply($o, $this->name($v)),
        ];
    }

    private function name(mixed $value): string
    {
        return \is_string($value) ? $value : throw new LogicException('openapi.invalid_documentation_declaration');
    }
}
