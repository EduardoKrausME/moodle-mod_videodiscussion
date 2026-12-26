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

/**
 * Tests serving uploaded videos.
 *
 * @package    mod_videodiscussion
 * @copyright  2026 Eduardo Kraus
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videodiscussion;

use advanced_testcase;
use context_course;
use context_module;
use required_capability_exception;

/**
 * Uploaded video URLs must resolve to files in the activity's own context.
 *
 * @covers ::videodiscussion_pluginfile
 * @covers \mod_videodiscussion\player::config
 */
final class pluginfile_test extends advanced_testcase {
    /** @var \stdClass Course containing the activity. */
    private $course;

    /** @var \stdClass Activity record. */
    private $activity;

    /** @var \cm_info Course module. */
    private $cm;

    /** @var context_module Activity context. */
    private $context;

    /**
     * Create an activity and an enrolled student for each request.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/videodiscussion/lib.php');

        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->activity = $generator->create_module('videodiscussion', [
            'course' => $this->course->id,
            'videosource' => 'upload',
        ]);
        $this->context = context_module::instance($this->activity->cmid);
        $user = $generator->create_user();
        $generator->enrol_user($user->id, $this->course->id, 'student');
        $this->setUser($user);
        $this->cm = get_fast_modinfo($this->course)->get_cm($this->activity->cmid);
    }

    /**
     * Store a small file through Moodle's File API.
     *
     * @param string $filepath Directory within the video area.
     * @param string $filename Filename.
     * @return \stored_file
     */
    private function create_video(string $filepath = '/', string $filename = 'sample.mp4'): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'mod_videodiscussion',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => $filepath,
            'filename' => $filename,
            'mimetype' => 'video/mp4',
        ], 'Video file lookup fixture.');
    }

    /**
     * Exercise file delivery without streaming bytes or terminating PHPUnit.
     *
     * A matching ETag makes core return before flushing output buffers. This
     * still requires the callback to locate the file and call send_stored_file().
     * Actual Range responses and playback require HTTP/browser integration tests.
     *
     * @param array $args File arguments after the area.
     * @param \stored_file $file Expected file.
     * @return mixed Callback result.
     */
    private function request_video(array $args, \stored_file $file) {
        $server = $_SERVER;
        $ignoreabort = ignore_user_abort();
        $status = http_response_code();
        try {
            $_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $file->get_contenthash() . '"';
            unset($_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['HTTP_RANGE']);
            return videodiscussion_pluginfile(
                $this->course, $this->cm, $this->context, 'video', $args, false, ['dontdie' => true]
            );
        } finally {
            $_SERVER = $server;
            ignore_user_abort($ignoreabort);
            http_response_code($status ?: 200);
        }
    }

    /**
     * Player URLs round-trip through the actual callback and File API.
     *
     * @dataProvider uploaded_video_provider
     * @param string $filepath Stored directory.
     * @param string $filename Stored filename.
     * @param bool $slasharguments Whether paths are encoded in the URL path.
     */
    public function test_uploaded_video_url_resolves(string $filepath, string $filename, bool $slasharguments): void {
        global $CFG;

        $CFG->slasharguments = $slasharguments;
        $file = $this->create_video($filepath, $filename);
        $config = player::config($this->activity, $this->context);
        $this->assertTrue($config['html5']);
        $this->assertFalse($config['youtube']);
        $this->assertFalse($config['vimeo']);

        if ($slasharguments) {
            $path = rawurldecode(substr($config['url'], strlen($CFG->wwwroot . '/pluginfile.php')));
        } else {
            parse_str(parse_url($config['url'], PHP_URL_QUERY), $params);
            $path = $params['file'];
        }
        $prefix = '/' . $this->context->id . '/mod_videodiscussion/video/';
        $this->assertSame($prefix . '0' . $filepath . $filename, $path);
        $args = explode('/', substr($path, strlen($prefix)));
        $this->assertNull($this->request_video($args, $file));
    }

    /**
     * Valid paths, including a directory named zero and encoded filenames.
     *
     * @return array
     */
    public static function uploaded_video_provider(): array {
        return [
            'root' => ['/', 'sample.mp4', true],
            'subdirectory' => ['/clips/', 'sample.mp4', true],
            'zero directory' => ['/0/', 'sample.mp4', true],
            'unicode filename' => ['/aulas/', 'Aula de introdução 01.mp4', true],
            'query URL' => ['/', 'Aula de introdução 01.mp4', false],
        ];
    }

    /**
     * Invalid requests must not alias an existing video or return a directory.
     *
     * @dataProvider invalid_arguments_provider
     * @param array $args Requested file arguments.
     */
    public function test_invalid_arguments_are_rejected(array $args): void {
        $file = $this->create_video();
        $this->assertFalse($this->request_video($args, $file));
    }

    /**
     * Missing arguments, noncanonical item IDs and nonexistent files.
     *
     * @return array
     */
    public static function invalid_arguments_provider(): array {
        return [
            'empty' => [[]],
            'item only' => [['0']],
            'missing item' => [['sample.mp4']],
            'different item' => [['1', 'sample.mp4']],
            'nonnumeric item' => [['abc', 'sample.mp4']],
            'leading zero' => [['00', 'sample.mp4']],
            'decimal item' => [['0.0', 'sample.mp4']],
            'missing file' => [['0', 'missing.mp4']],
            'directory' => [['0', '.']],
            'empty filename' => [['0', '']],
        ];
    }

    /**
     * The callback must not serve files from another activity's context.
     */
    public function test_other_activity_file_is_not_served(): void {
        $file = $this->create_video();
        $other = $this->getDataGenerator()->create_module('videodiscussion', ['course' => $this->course->id]);
        $this->context = context_module::instance($other->cmid);
        $this->cm = get_fast_modinfo($this->course)->get_cm($other->cmid);
        $this->assertFalse($this->request_video(['0', 'sample.mp4'], $file));
    }

    /**
     * Other areas and non-module contexts are rejected before file delivery.
     */
    public function test_invalid_area_and_context_are_rejected(): void {
        $this->assertFalse(videodiscussion_pluginfile(
            $this->course, $this->cm, $this->context, 'other', ['0', 'sample.mp4'], false
        ));
        $this->assertFalse(videodiscussion_pluginfile(
            $this->course, $this->cm, context_course::instance($this->course->id), 'video', ['0', 'sample.mp4'], false
        ));
    }

    /**
     * Enrolment alone does not bypass the activity's view capability.
     */
    public function test_view_capability_is_required(): void {
        global $DB, $USER;

        $file = $this->create_video();
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/videodiscussion:view', CAP_PROHIBIT, $studentrole, $this->context->id);
        $this->setUser($USER->id);
        $this->expectException(required_capability_exception::class);
        $this->request_video(['0', 'sample.mp4'], $file);
    }

    /**
     * An anonymous Range request must fail authentication before file delivery.
     */
    public function test_login_is_required(): void {
        global $CFG;

        $this->create_video();
        $CFG->autologinguests = 0;
        $this->setUser(null);
        $server = $_SERVER;
        $this->expectException(\require_login_exception::class);
        try {
            $_SERVER['HTTP_RANGE'] = 'bytes=0-';
            videodiscussion_pluginfile(
                $this->course, $this->cm, $this->context, 'video', ['0', 'sample.mp4'], false
            );
        } finally {
            $_SERVER = $server;
        }
    }
}
