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
 * Displays a pledge instance and records its acceptance.
 *
 * @package   mod_pledge
 * @copyright 2025 Sergio Comerón <info@sergiocomeron.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname($_SERVER['SCRIPT_FILENAME'], 3) . '/config.php');
require_once(dirname(__FILE__) . '/lib.php');
require_once(dirname(__FILE__) . '/locallib.php');
require_once("$CFG->libdir/formslib.php");

// Configurar la página (ten en cuenta que debes ajustar el contexto y otros parámetros según corresponda).

global $USER, $SESSION;

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('pledge', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$pledge = $DB->get_record('pledge', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$PAGE->set_url('/mod/pledge/view.php', ['id' => $cm->id]);

$PAGE->set_title(format_string($pledge->name));
$PAGE->set_heading(format_string($course->fullname));

$contextmodule = context_module::instance($cm->id);

// Registrar que el usuario ha visto la actividad (evento estándar del módulo).
$event = \mod_pledge\event\course_module_viewed::create([
    'objectid' => $pledge->id,
    'context' => $contextmodule,
]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('course_modules', $cm);
$event->add_record_snapshot('pledge', $pledge);
$event->trigger();

// Verificar restricción de tiempo solo para estudiantes (no para profesores).
if (!has_capability('mod/pledge:viewattempts', $contextmodule)) {
    $now = time();
    $timeopen = $pledge->timeopen ?? 0;
    $timeclosed = $pledge->timeclosed ?? 0;

    // Comprobar si el pledge aún no está abierto.
    if ($timeopen > 0 && $now < $timeopen) {
        echo $OUTPUT->header();
        echo $OUTPUT->notification(get_string('pledgenotavailable', 'pledge', userdate($timeopen)), 'error');
        echo $OUTPUT->footer();
        exit;
    }

    // Comprobar si el pledge ya está cerrado.
    if ($timeclosed > 0 && $now > $timeclosed) {
        echo $OUTPUT->header();
        echo $OUTPUT->notification(get_string('pledgeclosed', 'pledge', userdate($timeclosed)), 'error');
        echo $OUTPUT->footer();
        exit;
    }
}

// Procesar eliminación si se recibe el parámetro 'deleteid'.
$deleteid = optional_param('deleteid', 0, PARAM_INT);
if ($deleteid && confirm_sesskey()) {
    $user = $DB->get_record('pledge_acceptance', ['id' => $deleteid], 'userid');
    $DB->delete_records('pledge_acceptance', ['id' => $deleteid]);
    // Actualizamos el estado de finalización a "incompleto" para el pledge.
    redirect($PAGE->url, get_string('deleted', 'pledge'));
}

$consentform = new \mod_pledge\form\consent_form($PAGE->url);
$mform = new \mod_pledge\form\accept_form($PAGE->url);

if (has_capability('mod/pledge:viewattempts', $contextmodule)) {
    echo $OUTPUT->header();

    // Hash del texto de consentimiento vigente, para detectar aceptaciones de versiones anteriores.
    $currentconsenthash = sha1((string)get_config('mod_pledge', 'dataconsent'));

    $records = $DB->get_records('pledge_acceptance', ['pledgeid' => $pledge->id]);

    // Mostrar una tabla con todos los pledge aceptados para este pledge.
    $table = new html_table();
    $table->head = [
        get_string('user'),
        get_string('timeconsented', 'pledge'),
        get_string('consentversioncol', 'pledge'),
        get_string('timeaccepted', 'pledge'),
        get_string('acceptedtexts', 'pledge'),
        get_string('delete', 'pledge'),
    ];

    if ($records) {
        foreach ($records as $record) {
            $user = $DB->get_record(
                'user',
                ['id' => $record->userid],
                'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename'
            );
            $fullname = fullname($user);
            $deleteurl = new moodle_url($PAGE->url, [
                'deleteid' => $record->id,
                'sesskey' => sesskey(),
            ]);
            // Agregamos un enlace de eliminación con confirmación.
            $deleteaction = html_writer::link(
                $deleteurl,
                get_string('delete', 'pledge'),
                ['onclick' => 'return confirm("' . get_string('confirmdelete', 'pledge') . '");']
            );
            $consented = !empty($record->consenttime) ? userdate($record->consenttime) : '-';

            // Estado de la versión del consentimiento aceptada.
            if (empty($record->consentversion)) {
                $consentstatus = '-';
            } else if ($record->consentversion === $currentconsenthash) {
                $consentstatus = html_writer::tag(
                    'span',
                    html_writer::tag('i', '', ['class' => 'fa fa-check-circle']) . ' '
                    . get_string('consentcurrent', 'pledge'),
                    ['class' => 'text-success']
                );
            } else {
                $consentstatus = html_writer::tag(
                    'span',
                    html_writer::tag('i', '', ['class' => 'fa fa-exclamation-triangle']) . ' '
                    . get_string('consentoutdated', 'pledge'),
                    ['class' => 'text-warning']
                );
            }

            // Enlace al visor con el texto exacto que aceptó este usuario.
            $viewurl = new moodle_url('/mod/pledge/viewtext.php', [
                'id' => $cm->id,
                'acceptanceid' => $record->id,
            ]);
            $viewlink = html_writer::link($viewurl, get_string('viewtext', 'pledge'));

            $row = [
                $fullname,
                $consented,
                $consentstatus,
                userdate($record->timeaccepted),
                $viewlink,
                $deleteaction,
            ];
            $table->data[] = $row;
        }
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('nopledges', 'pledge'));
    }
} else if ($DB->record_exists('pledge_acceptance', ['pledgeid' => $pledge->id, 'userid' => $USER->id])) {
    echo $OUTPUT->header();
    // Si el usuario ya ha aceptado, mostramos el mensaje correspondiente.
    $alreadyhtml = html_writer::div(
        html_writer::tag('i', '', ['class' => 'fa fa-info-circle']) . ' ' . get_string('alreadyaccepted', 'pledge'),
        'alert alert-info'
    );
    if (!empty($pledge->linkedactivity)) {
        // Supongamos que linkedactivity almacena el id del course module.
        $cmactivity = $DB->get_record('course_modules', ['id' => $pledge->linkedactivity], '*', MUST_EXIST);
        // Obtenemos el nombre del módulo consultando la tabla 'modules'.
        $moduleinfo = $DB->get_record('modules', ['id' => $cmactivity->module], 'name', MUST_EXIST);
        // Construir la URL: usualmente es /mod/<modulename>/view.php?id=<course_module_id>.
        $activityurl = new moodle_url('/mod/' . $moduleinfo->name . '/view.php', ['id' => $cmactivity->id]);
        $alreadyhtml .= html_writer::div(
            html_writer::link($activityurl, get_string('linkedactivity', 'pledge'), ['class' => 'btn btn-primary']),
            'text-center'
        );
    }
    echo html_writer::div($alreadyhtml, 'pledge-consent');
} else if ($data = $mform->get_data()) {
    // Salvaguarda: no registramos nada si no consta el consentimiento del paso 1.
    if (empty($data->consentgiven)) {
        echo $OUTPUT->header();
        $dataconsent = get_config('mod_pledge', 'dataconsent');
        echo pledge_render_consent_step(
            1,
            'data',
            get_string('consentstep1title', 'pledge'),
            get_string('consentstep1subtitle', 'pledge'),
            !empty($dataconsent) ? format_text($dataconsent, FORMAT_HTML) : '',
            $consentform->render()
        );
        echo $OUTPUT->footer();
        exit;
    }

    // Guardamos el registro de aceptación junto con la prueba del consentimiento.
    // timeaccepted = momento de aceptar el código de honor (paso 2).
    // consenttime  = momento real en que se consintió el tratamiento de datos (paso 1);
    // se recupera de la sesión y, como salvaguarda, cae a time() si no está disponible.
    // consentversion / honorversion = hash de cada texto aceptado; pledge_store_text_version
    // guarda además el contenido exacto para poder recuperarlo después.
    $dataconsent = get_config('mod_pledge', 'dataconsent');
    $honorcode = get_config('mod_pledge', 'globalhonorcode');
    $consenttime = !empty($SESSION->pledge_consenttime[$pledge->id])
        ? $SESSION->pledge_consenttime[$pledge->id]
        : time();
    $record = new stdClass();
    $record->pledgeid       = $pledge->id;
    $record->userid         = $USER->id;
    $record->timeaccepted   = time();
    $record->consenttime    = $consenttime;
    $record->consentversion = pledge_store_text_version($dataconsent);
    $record->honorversion   = pledge_store_text_version($honorcode);
    $DB->insert_record('pledge_acceptance', $record);
    unset($SESSION->pledge_consenttime[$pledge->id]);

    if (get_config('mod_pledge', 'sendjustificantes')) {
        // Lanzar la tarea sendjustification.
        // Crear una instancia de la tarea adhoc.
        $task = new \mod_pledge\task\sendjustification();
        // Establecer los datos personalizados si se necesitan.
        $customdata = [
            'pledgeid' => $pledge->id,
        ];
        $task->set_custom_data($customdata);
        // Encolar la tarea.
        \core\task\manager::queue_adhoc_task($task);
    }

    // Marcamos el pledge como completado utilizando el course module del pledge.
    $completion = new completion_info($course);
    $completion->set_module_viewed($cm);
    echo $OUTPUT->header();
    $successhtml = html_writer::div(
        html_writer::tag('i', '', ['class' => 'fa fa-check-circle']) . ' ' . get_string('pledgeaccepted', 'pledge'),
        'alert alert-success'
    );
    // Si hay actividad vinculada, mostramos un botón para entrar.
    if (!empty($pledge->linkedactivity)) {
        $cmactivity = $DB->get_record('course_modules', ['id' => $pledge->linkedactivity], '*', MUST_EXIST);
        $moduleinfo = $DB->get_record('modules', ['id' => $cmactivity->module], 'name', MUST_EXIST);
        $activityurl = new moodle_url('/mod/' . $moduleinfo->name . '/view.php', ['id' => $cmactivity->id]);
        $successhtml .= html_writer::div(
            html_writer::link($activityurl, get_string('linkedactivity', 'pledge'), ['class' => 'btn btn-primary']),
            'text-center'
        );
    }
    echo html_writer::div($successhtml, 'pledge-consent');
} else if ($consentform->get_data()) {
    // Paso 2: el consentimiento ya se otorgó. Sellamos el momento real del consentimiento
    // (paso 1) en la sesión para guardarlo al confirmar el código de honor. Se hace en el
    // servidor (no en un campo oculto) para que no sea manipulable por el usuario.
    if (empty($SESSION->pledge_consenttime[$pledge->id])) {
        $SESSION->pledge_consenttime[$pledge->id] = time();
    }
    echo $OUTPUT->header();
    $globalhonorcode = get_config('mod_pledge', 'globalhonorcode');
    echo pledge_render_consent_step(
        2,
        'honor',
        get_string('consentstep2title', 'pledge'),
        get_string('consentstep2subtitle', 'pledge'),
        !empty($globalhonorcode) ? format_text($globalhonorcode) : '',
        $mform->render()
    );
} else {
    // Paso 1: información y consentimiento del tratamiento de datos.
    echo $OUTPUT->header();
    $dataconsent = get_config('mod_pledge', 'dataconsent');
    echo pledge_render_consent_step(
        1,
        'data',
        get_string('consentstep1title', 'pledge'),
        get_string('consentstep1subtitle', 'pledge'),
        !empty($dataconsent) ? format_text($dataconsent, FORMAT_HTML) : '',
        $consentform->render()
    );
}

echo $OUTPUT->footer();
