<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The baseline schema loads in one transaction. The other programs of a new box run already while it loads:
 * on a slow disk six of them each made an instance_settings row before the rule "one live row" was there, the
 * rule then failed without a word, and the box refused its first person: "This box already has an owner."
 * (test PC of the install image, 2026-12-26). In one transaction they see nothing until all of it is there.
 */
class BaselineSchemaOneTransactionTest extends TestCase
{
    public function test_the_other_programs_see_the_schema_only_when_it_is_whole(): void
    {
        $sql = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/../../database/schema/pgsql-schema.sql'));

        $begin = strpos($sql, "\nBEGIN;\n");
        $this->assertNotFalse($begin, 'the file opens a transaction');
        $this->assertLessThan(strpos($sql, 'CREATE '), $begin, 'before the first table');
        $this->assertStringEndsWith("\nCOMMIT;\n", $sql, 'and closes it at the end');
        $this->assertSame(1, preg_match_all('/^COMMIT;$/m', $sql));
        // Parts that the PostGIS image made before are passed over, as they were without the transaction.
        $this->assertLessThan($begin, strpos($sql, '\set ON_ERROR_ROLLBACK on'));
        $this->assertStringContainsString('CREATE UNIQUE INDEX instance_settings_singleton_idx ON public.instance_settings', $sql);
    }
}
