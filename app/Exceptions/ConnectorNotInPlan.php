<?php

namespace App\Exceptions;

class ConnectorNotInPlan extends EntitlementException
{
    public function __construct(public readonly string $platform, string $name)
    {
        parent::__construct("{$name} is not included in your plan.");
    }

    public function code(): string
    {
        return 'connector_not_in_plan';
    }

    public function title(): string
    {
        return 'Connector not in plan';
    }

    /**
     * @return array{connector: string}
     */
    public function context(): array
    {
        return [
            'connector' => $this->platform,
        ];
    }
}
