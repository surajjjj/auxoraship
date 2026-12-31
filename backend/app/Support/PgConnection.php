<?php

namespace App\Support;

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/** Dates in queries keep their microseconds, so "due now" also finds work saved earlier in the same second. */
final class PgConnection extends PostgresConnection
{
    protected function getDefaultQueryGrammar()
    {
        return new class($this) extends PostgresGrammar
        {
            public function getDateFormat()
            {
                return 'Y-m-d H:i:s.uP';
            }
        };
    }
}
