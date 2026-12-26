<?php

declare(strict_types=1);

namespace App\Tests\Support\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final readonly class SqlQueryCounterMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(
                #[\SensitiveParameter]
                array $params,
            ): DriverConnection {
                $connection = parent::connect($params);

                return new class($connection) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        if (!SqlQueryCounter::isActive()) {
                            return parent::prepare($sql);
                        }

                        $statement = parent::prepare($sql);

                        return new class($statement, $sql) extends AbstractStatementMiddleware {
                            public function __construct(
                                Statement $wrappedStatement,
                                private readonly string $sql,
                            ) {
                                parent::__construct($wrappedStatement);
                            }

                            public function execute(): Result
                            {
                                SqlQueryCounter::record($this->sql);

                                return parent::execute();
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        if (SqlQueryCounter::isActive()) {
                            SqlQueryCounter::record($sql);
                        }

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        if (SqlQueryCounter::isActive()) {
                            SqlQueryCounter::record($sql);
                        }

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
