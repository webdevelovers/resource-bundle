<?php

declare(strict_types=1);

namespace WebDevelovers\ResourceBundle\Index\Definition\Filter;

final readonly class PredefinedFilter implements FilterDefinitionInterface
{
    /**
     * @param list<array{field: string, operator: string, value: mixed, display_value?: mixed}> $criteria
     */
    public function __construct(
        private string $name,
        private array $criteria,
        private string|null $label = null,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'predefined';
    }

    public function getLabel(): string|null
    {
        return $this->label;
    }

    /** @return array{criteria: list<array{field: string, operator: string, value: mixed, display_value?: mixed}>} */
    public function getOptions(): array
    {
        return [
            'criteria' => $this->criteria,
        ];
    }
}
