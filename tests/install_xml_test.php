<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_presenterai;

/**
 * db/install.xml and the upgrade script declare nothing XMLDB has to fix up.
 *
 * XMLDB reports a column it repairs, such as a CHAR NOT NULL column with an
 * empty-string default, only through an xmldb_debug() hook that a phpunit init
 * doesn't define, while a CI install treats the report as fatal. So the test
 * reads the error XMLDB stores on each field instead of waiting for debugging().
 *
 * @package    mod_presenterai
 * @category   test
 * @copyright  2026 Saylor Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class install_xml_test extends \advanced_testcase {
    /**
     * Every table and field in install.xml loads without an XMLDB error or debugging.
     *
     * @covers \xmldb_file
     * @return void
     */
    public function test_install_xml_loads_without_xmldb_errors(): void {
        global $CFG;

        $file = new \xmldb_file($CFG->dirroot . '/mod/presenterai/db/install.xml');
        $this->assertTrue($file->fileExists());
        $this->assertTrue($file->loadXMLStructure());
        $this->assertTrue($file->isLoaded());
        $this->assertDebuggingNotCalled();

        $tables = $file->getStructure()->getTables();
        $this->assertNotEmpty($tables);
        foreach ($tables as $table) {
            $this->assertSame('', (string) $table->getError(), $table->getName());
            foreach ($table->getFields() as $field) {
                $this->assertSame('', (string) $field->getError(), $table->getName() . '.' . $field->getName());
            }
        }
    }

    /**
     * No CHAR NOT NULL field in install.xml or the upgrade script has an empty-string default.
     *
     * @covers \xmldb_field
     * @return void
     */
    public function test_no_char_not_null_column_has_an_empty_default(): void {
        global $CFG;

        $xml = simplexml_load_file($CFG->dirroot . '/mod/presenterai/db/install.xml');
        $this->assertNotFalse($xml);
        $checked = 0;
        foreach ($xml->xpath('//TABLE/FIELDS/FIELD') as $field) {
            if ((string) $field['TYPE'] !== 'char' || (string) $field['NOTNULL'] !== 'true') {
                continue;
            }
            $checked++;
            if (isset($field['DEFAULT'])) {
                $this->assertNotSame('', (string) $field['DEFAULT'], (string) $field['NAME']);
            }
        }
        $this->assertGreaterThan(0, $checked);

        // The upgrade script builds the same columns with add_field(): an XMLDB_NOTNULL char with '' as the default.
        $upgrade = file_get_contents($CFG->dirroot . '/mod/presenterai/db/upgrade.php');
        $this->assertSame(
            0,
            preg_match_all("~XMLDB_TYPE_CHAR,[^;]*XMLDB_NOTNULL,\s*null,\s*''\s*\)~", $upgrade),
            'An upgrade step declares a CHAR NOT NULL column with an empty-string default.'
        );
    }
}
