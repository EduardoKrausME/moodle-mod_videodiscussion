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
 * Library functions for Video Discussion.
 *
 * @package    mod_videodiscussion
 * @copyright  2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Declares Moodle features supported by the activity.
 *
 * @param string $feature
 * @return mixed
 */
function videodiscussion_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_COMPLETION_HAS_RULES:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_COLLABORATION;
        default:
            return null;
    }
}

/**
 * Adds an activity instance.
 *
 * @param stdClass $data
 * @param mod_videodiscussion_mod_form|null $mform
 * @return int
 */
function videodiscussion_add_instance($data, $mform = null) {
    global $DB;

    $now = time();
    $data->timecreated = $now;
    $data->timemodified = $now;
    $data->id = $DB->insert_record('videodiscussion', $data);

    $context = context_module::instance($data->coursemodule);
    if (!empty($data->videofile)) {
        file_save_draft_area_files(
            $data->videofile,
            $context->id,
            'mod_videodiscussion',
            'video',
            0,
            ['subdirs' => false, 'maxfiles' => 1]
        );
    }

    videodiscussion_grade_item_update($data);
    return $data->id;
}

/**
 * Updates an activity instance.
 *
 * @param stdClass $data
 * @param mod_videodiscussion_mod_form|null $mform
 * @return bool
 */
function videodiscussion_update_instance($data, $mform = null) {
    global $DB;

    $old = $DB->get_record('videodiscussion', ['id' => $data->instance], '*', MUST_EXIST);
    $context = context_module::instance($data->coursemodule);
    $mediachanged = videodiscussion_media_changed($old, $data, $context);

    $data->id = $data->instance;
    $data->timemodified = time();
    $DB->update_record('videodiscussion', $data);

    if (isset($data->videofile)) {
        file_save_draft_area_files(
            $data->videofile,
            $context->id,
            'mod_videodiscussion',
            'video',
            0,
            ['subdirs' => false, 'maxfiles' => 1]
        );
    }

    if ($mediachanged) {
        $DB->delete_records('videodiscussion_progress', ['videodiscussionid' => $data->id]);
        $course = get_course($data->course);
        $cm = get_coursemodule_from_id('videodiscussion', $data->coursemodule, 0, false, MUST_EXIST);
        (new completion_info($course))->reset_all_state($cm);
    }

    videodiscussion_grade_item_update($data);
    videodiscussion_update_grades($data);
    return true;
}

/**
 * Deletes an activity instance.
 *
 * @param int $id
 * @return bool
 */
function videodiscussion_delete_instance($id) {
    global $DB;

    $activity = $DB->get_record('videodiscussion', ['id' => $id]);
    if (!$activity) {
        return false;
    }

    $cm = get_coursemodule_from_instance('videodiscussion', $id);
    $context = $cm ? context_module::instance($cm->id) : null;

    $threadids = $DB->get_fieldset_select('videodiscussion_threads', 'id', 'videodiscussionid = ?', [$id]);
    if ($threadids) {
        [$insql, $params] = $DB->get_in_or_equal($threadids, SQL_PARAMS_NAMED);
        $DB->delete_records_select('videodiscussion_posts', "threadid {$insql}", $params);
    }
    $DB->delete_records('videodiscussion_threads', ['videodiscussionid' => $id]);
    $DB->delete_records('videodiscussion_progress', ['videodiscussionid' => $id]);
    $DB->delete_records('videodiscussion_grades', ['videodiscussionid' => $id]);
    $DB->delete_records('videodiscussion', ['id' => $id]);

    if ($context) {
        get_file_storage()->delete_area_files($context->id, 'mod_videodiscussion');
    }

    videodiscussion_grade_item_delete($activity);
    return true;
}

/**
 * Serves uploaded videos.
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool|null
 */
function videodiscussion_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_MODULE || $filearea !== 'video') {
        return false;
    }
    require_login($course, true, $cm);
    require_capability('mod/videodiscussion:view', $context);

    $file = videodiscussion_get_video_file($context, $args);
    if (!$file) {
        return false;
    }
    send_stored_file($file, DAYSECS, 0, false, $options);
}

/**
 * Resolves an uploaded video without sending HTTP headers or file content.
 *
 * The caller must enforce access to the activity before using the file.
 *
 * @param context_module $context Activity context.
 * @param array $args File arguments after the video area.
 * @return stored_file|false
 */
function videodiscussion_get_video_file(context_module $context, array $args) {
    if (count($args) < 2 || (string)array_shift($args) !== '0') {
        return false;
    }

    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_videodiscussion', 'video', 0, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    return $file;
}

/**
 * Updates or creates the gradebook item.
 *
 * @param stdClass $activity
 * @param mixed $grades
 * @return int
 */
function videodiscussion_grade_item_update($activity, $grades = null) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $params = [
        'itemname' => $activity->name,
        'gradetype' => GRADE_TYPE_VALUE,
        'grademin' => 0,
        'grademax' => max(0, (float)$activity->grade),
    ];
    if ((float)$activity->grade <= 0) {
        $params['gradetype'] = GRADE_TYPE_NONE;
    }

    return grade_update(
        'mod/videodiscussion',
        $activity->course,
        'mod',
        'videodiscussion',
        $activity->id,
        0,
        $grades,
        $params
    );
}

/**
 * Deletes the gradebook item.
 *
 * @param stdClass $activity
 * @return int
 */
function videodiscussion_grade_item_delete($activity) {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    return grade_update(
        'mod/videodiscussion',
        $activity->course,
        'mod',
        'videodiscussion',
        $activity->id,
        0,
        null,
        ['deleted' => 1]
    );
}

/**
 * Sends participation grades to the gradebook.
 *
 * @param stdClass $activity
 * @param int $userid
 * @param bool $nullifnone
 * @return void
 */
function videodiscussion_update_grades($activity, $userid = 0, $nullifnone = true) {
    global $DB;

    if ((float)$activity->grade <= 0) {
        videodiscussion_grade_item_update($activity);
        return;
    }

    $params = ['videodiscussionid' => $activity->id];
    if ($userid) {
        $params['userid'] = $userid;
    }
    $records = $DB->get_records('videodiscussion_grades', $params);
    $grades = [];
    foreach ($records as $record) {
        $grades[$record->userid] = (object)[
            'userid' => $record->userid,
            'rawgrade' => $record->grade,
            'feedback' => $record->feedback,
            'feedbackformat' => FORMAT_PLAIN,
        ];
    }
    if ($userid && !$grades && $nullifnone) {
        $grades[$userid] = (object)['userid' => $userid, 'rawgrade' => null];
    }
    videodiscussion_grade_item_update($activity, $grades ?: null);
}

/**
 * Returns cached course-module data including custom completion settings.
 *
 * @param stdClass $coursemodule
 * @return cached_cm_info|false
 */
function videodiscussion_get_coursemodule_info($coursemodule) {
    global $DB;

    $activity = $DB->get_record(
        'videodiscussion',
        ['id' => $coursemodule->instance],
        'id,name,intro,introformat,completionpercent,completionwatch,completionmandatory'
    );
    if (!$activity) {
        return false;
    }

    $result = new cached_cm_info();
    $result->name = $activity->name;

    if ($coursemodule->showdescription) {
        $result->content = format_module_intro('videodiscussion', $activity, $coursemodule->id, false);
    }

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $result->customdata['customcompletionrules']['completionwatch'] = !empty($activity->completionwatch)
            ? (int)$activity->completionpercent
            : 0;
        $result->customdata['customcompletionrules']['completionmandatory'] = (int)$activity->completionmandatory;
    }

    return $result;
}

/**
 * Returns human-readable descriptions of active custom completion rules.
 *
 * @param cm_info|stdClass $cm
 * @return array
 */
function mod_videodiscussion_get_completion_active_rule_descriptions($cm) {
    if (empty($cm->customdata['customcompletionrules'])
            || $cm->completion != COMPLETION_TRACKING_AUTOMATIC) {
        return [];
    }

    $descriptions = [];
    if (!empty($cm->customdata['customcompletionrules']['completionwatch'])) {
        $descriptions[] = get_string(
            'completiondetail:percent',
            'videodiscussion',
            (int)$cm->customdata['customcompletionrules']['completionwatch']
        );
    }
    if (!empty($cm->customdata['customcompletionrules']['completionmandatory'])) {
        $descriptions[] = get_string('completiondetail:mandatory', 'videodiscussion');
    }

    return $descriptions;
}

/**
 * Checks whether the configured video changed.
 *
 * @param stdClass $old
 * @param stdClass $new
 * @param context_module $context
 * @return bool
 */
function videodiscussion_media_changed(stdClass $old, stdClass $new, context_module $context) {
    if ((string)$old->videosource !== (string)$new->videosource) {
        return true;
    }

    if ((string)$new->videosource !== 'upload') {
        return (string)$old->videourl !== (string)$new->videourl;
    }

    if (empty($new->videofile)) {
        return false;
    }

    global $USER;
    $fs = get_file_storage();
    $storedfiles = $fs->get_area_files($context->id, 'mod_videodiscussion', 'video', 0, 'id', false);
    $storedfile = reset($storedfiles);
    $storedhash = $storedfile ? $storedfile->get_contenthash() : '';

    $usercontext = context_user::instance($USER->id);
    $draftfiles = $fs->get_area_files($usercontext->id, 'user', 'draft', (int)$new->videofile, 'id', false);
    $draftfile = reset($draftfiles);
    $drafthash = $draftfile ? $draftfile->get_contenthash() : '';

    return $storedhash !== $drafthash;
}
