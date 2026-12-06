<?php

declare(strict_types=1);

namespace App\Middleware\Monitoring;

use App\Service\Monitor;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * Heavily inspired by https://github.com/inspector-apm/inspector-symfony/blob/master/src/Doctrine/Middleware/V4/Statement.php.
 */
class DoctrineStatementMiddleware extends AbstractStatementMiddleware
{
    private array $parameters = [];

    public function __construct(
        protected readonly Statement $statement,
        private readonly Monitor $monitor,
        private string $sql,
    ) {
        parent::__construct($statement);
    }

    #[\Override]
    public function bindValue($param, $value, $type = ParameterType::STRING): void
    {
        $this->parameters[$param] = $value;

        parent::bindValue($param, $value, $type);
    }

    #[\Override]
    public function execute(): Result
    {
        if (!$this->monitor->shouldRecordQueries() || null === $this->monitor->currentContext) {
            return parent::execute();
        }

        $this->monitor->startQuery($this->sql, $this->parameters);

        try {
            return parent::execute();
        } finally {
            $this->monitor->endQuery();
        }
    }
}
