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
 * Settings of Mini app: the page "Manage backends"
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$ADMIN->add('modsettings', new admin_category(
    'modminiappfolder',
    new lang_string('pluginname', 'mod_miniapp'),
    $module->is_enabled() === false
));

$settings = new admin_settingpage(
    $section,
    new lang_string('managebackends', 'mod_miniapp'),
    'moodle/site:config',
    $module->is_enabled() === false
);
$settings->add(new \core_admin\admin\admin_setting_plugin_manager(
    'miniappbackend',
    \mod_miniapp\table\backend_management_table::class,
    'mod_miniapp_managebackends',
    new lang_string('managebackends', 'mod_miniapp')
));
$ADMIN->add('modminiappfolder', $settings);
$settings = null;
