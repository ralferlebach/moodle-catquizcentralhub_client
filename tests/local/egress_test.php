<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace catquizcentralhub_client\local;

use advanced_testcase;
use catquizcentralhub_client\client\response_submitter;
use catquizcentralhub_client\external\fetch_parameters;
use catquizcentralhub_client\task\scheduled_submit_responses;
use curl;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/filelib.php');

/**
 * Nothing leaves the instance while synchronisation is off - counted, not read from the source (local_catquiz #65,
 * re-audit 27.10.2026).
 *
 * Every test queues one mocked HTTP answer before the action. A request made by the action would take it; asked for
 * afterwards, it is still there only if no request was made. The credentials and the scale list are set in every
 * case: the switch alone must stop the data, as in the reported case "credentials stay, synchronisation is switched
 * off".
 *
 * @package    catquizcentralhub_client
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \catquizcentralhub_client\client\response_submitter
 * @covers \catquizcentralhub_client\external\fetch_parameters
 * @covers \catquizcentralhub_client\task\scheduled_submit_responses
 */
final class egress_test extends advanced_testcase {
    /** @var string The mocked answer that shows whether a request was made. */
    private const SENTINEL = '{"status":false,"message":"probe: no request was made"}';

    /**
     * Credentials and a scale that may be synchronised; returns the scale.
     *
     * @return \stdClass
     */
    private function configured_scale(): \stdClass {
        global $DB;
        set_config('central_host', 'https://hub.example.invalid', 'catquizcentralhub_client');
        set_config('central_token', 'secret', 'catquizcentralhub_client');
        set_config('node_scale_labels', "K1\n", 'catquizcentralhub_client');
        $id = $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => 'K1 scale', 'label' => 'K1', 'parentid' => 0, 'contextid' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        return $DB->get_record('local_catquiz_catscales', ['id' => $id]);
    }

    /**
     * Runs the action and returns whether it made an HTTP request.
     *
     * @param callable $action
     * @return bool
     */
    private function makes_a_request(callable $action): bool {
        curl::mock_response(self::SENTINEL);
        try {
            $action();
        } catch (\moodle_exception $e) {
            // A refusal is a fine outcome here; whether something was sent is the question.
            $this->assertNotEmpty($e->errorcode);
        }
        $left = (new curl())->get('https://hub.example.invalid/probe');
        return $left !== self::SENTINEL;
    }

    /**
     * Switched off: the task, the submitter called directly and the parameter fetch send nothing, and no event says
     * that responses were submitted.
     */
    public function test_switched_off_nothing_is_sent(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $scale = $this->configured_scale();
        set_config('enable_sync_as_node', 0, 'catquizcentralhub_client');
        $sink = $this->redirectEvents();

        $this->assertFalse($this->makes_a_request(function () {
            ob_start();
            try {
                (new scheduled_submit_responses())->execute();
            } finally {
                ob_end_clean();
            }
        }), 'The task sent a request.');
        $this->assertFalse($this->makes_a_request(
            fn() => (new response_submitter('https://hub.example.invalid', 'secret', 'K1', 1))->submit_responses()
        ), 'The submitter sent a request.');
        $this->assertFalse(
            $this->makes_a_request(fn() => fetch_parameters::execute((int) $scale->id)),
            'The parameter fetch sent a request.'
        );

        $submitted = array_filter($sink->get_events(), fn($e) => $e instanceof \catquizcentralhub_client\event\responses_submitted);
        $this->assertSame([], array_values($submitted));
    }

    /**
     * Switched on, then off again with the credentials kept: from then on nothing is sent.
     */
    public function test_switched_off_after_use_nothing_is_sent(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $scale = $this->configured_scale();
        set_config('enable_sync_as_node', 1, 'catquizcentralhub_client');
        $this->assertTrue(sync_policy::is_enabled());
        set_config('enable_sync_as_node', 0, 'catquizcentralhub_client');

        $this->assertFalse($this->makes_a_request(fn() => fetch_parameters::execute((int) $scale->id)));
        $this->assertFalse($this->makes_a_request(
            fn() => (new response_submitter('https://hub.example.invalid', 'secret', 'K1', 1))->submit_responses()
        ));
    }

    /**
     * Switched on: a scale outside the list is refused before anything is sent; the allowed one does reach the hub -
     * the probe sees the request, so a "nothing sent" above is not a probe that never sees anything.
     */
    public function test_switched_on_only_the_allowed_scale_is_sent(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $scale = $this->configured_scale();
        set_config('enable_sync_as_node', 1, 'catquizcentralhub_client');
        $other = $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => 'K2 scale', 'label' => 'K2', 'parentid' => 0, 'contextid' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->assertFalse(
            $this->makes_a_request(fn() => fetch_parameters::execute((int) $other)),
            'A scale outside the list reached the hub.'
        );
        $this->assertFalse($this->makes_a_request(
            fn() => (new response_submitter('https://hub.example.invalid', 'secret', 'K2', 1))->submit_responses()
        ), 'A scale outside the list reached the hub.');
        $this->assertTrue(
            $this->makes_a_request(fn() => fetch_parameters::execute((int) $scale->id)),
            'The allowed scale did not reach the hub: the probe would not see a request at all.'
        );
    }
}
