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

namespace mod_miniapp;

/**
 * Text and file fields that the backends validate the same way
 *
 * A text field is a string: "text" has no HTML tags, "html" is cleaned before it is stored, "rawtext" is stored as it
 * is sent and never shown as HTML. A file field lists the files that the user uploads, with the types it accepts.
 *
 * @package    mod_miniapp
 * @copyright  Marina Glancy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class field_types {
    /** @var string Field type: plain text, without HTML tags */
    public const TYPE_TEXT = 'text';

    /** @var string Field type: HTML, cleaned before it is stored */
    public const TYPE_HTML = 'html';

    /** @var string Field type: any text, stored as it is sent, never to be shown as HTML */
    public const TYPE_RAWTEXT = 'rawtext';

    /** @var string[] Field types whose values are strings */
    public const TEXT_TYPES = [self::TYPE_TEXT, self::TYPE_HTML, self::TYPE_RAWTEXT];

    /** @var string Field type: files that the user uploads */
    public const TYPE_FILE = 'file';

    /** @var int Maximum length of a text value, in characters, for a text field without a limit */
    public const TEXT_LIMIT = 255;

    /** @var int Highest limit that a text field can set */
    public const TEXT_LIMIT_MAX = 10000;

    /** @var int Highest number of files that a file field can allow */
    public const MAXFILES_MAX = 20;

    /**
     * Whether a text has an HTML tag: "<" followed by a letter, "/", "!" or "?", where the HTML parser starts an
     * element, an end tag, a comment or a declaration
     *
     * @param string $text
     * @return bool
     */
    public static function has_tag(string $text): bool {
        return (bool)preg_match('~<[a-z/!?]~i', $text);
    }

    /**
     * Checks the value of a text field
     *
     * @param string $type one of TEXT_TYPES
     * @param mixed $value
     * @param int|null $limit the most characters, null for no check
     * @return string|null null if the value is valid; what was expected when the app did not send a string, to show in
     *     an error with the field
     * @throws \moodle_exception valuetexttoolong, valuetexttags: a message for the user who wrote the text
     */
    public static function check_text(string $type, mixed $value, ?int $limit): ?string {
        if (!is_string($value)) {
            return 'expected a string';
        }
        if ($limit !== null && \core_text::strlen($value) > $limit) {
            throw new \moodle_exception('valuetexttoolong', 'mod_miniapp', '', $limit);
        }
        if ($type === self::TYPE_TEXT && self::has_tag($value)) {
            throw new \moodle_exception('valuetexttags', 'mod_miniapp');
        }
        return null;
    }

    /**
     * Checks a number against its limits
     *
     * @param int|float $value
     * @param \stdClass $field with optional "min" and "max"
     * @throws \moodle_exception valuenumbermin, valuenumbermax: a message for the user who gave the number
     */
    public static function check_number(int|float $value, \stdClass $field): void {
        if (isset($field->min) && $value < $field->min) {
            throw new \moodle_exception('valuenumbermin', 'mod_miniapp', '', $field->min);
        }
        if (isset($field->max) && $value > $field->max) {
            throw new \moodle_exception('valuenumbermax', 'mod_miniapp', '', $field->max);
        }
    }

    /**
     * Checks the number of files of a file field
     *
     * @param \stdClass $field a valid file field
     * @param array $files
     * @throws \moodle_exception valuefilestoomany: a message for the user who chose the files
     */
    public static function check_maxfiles(\stdClass $field, array $files): void {
        if (count($files) > self::get_maxfiles($field)) {
            throw new \moodle_exception('valuefilestoomany', 'mod_miniapp', '', self::get_maxfiles($field));
        }
    }

    /**
     * Cleans the valid value of a text field, see check_text()
     *
     * @param string $type one of TEXT_TYPES
     * @param string $value
     * @return string|null the value to store; null for blank text, empty raw text, or html without text or images
     */
    public static function clean_text(string $type, string $value): ?string {
        if ($type === self::TYPE_RAWTEXT) {
            return $value === '' ? null : $value;
        }
        if ($type === self::TYPE_TEXT) {
            return trim($value) === '' ? null : $value;
        }
        // The cleaning decodes entities, which can spell a placeholder, see files::remove_placeholders().
        $value = files::remove_placeholders(clean_text($value, FORMAT_HTML));
        return self::get_plain_text($value) === '' && stripos($value, '<img') === false ? null : $value;
    }

    /**
     * The plain text of HTML: block elements and line breaks become spaces, the other tags go, entities are decoded
     *
     * Removing the tags and decoding the entities can spell a placeholder, which the text loses, see
     * files::remove_placeholders().
     *
     * @param string $html
     * @return string with the spaces collapsed and trimmed
     */
    public static function get_plain_text(string $html): string {
        $blocks = 'address|article|aside|blockquote|br|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|ol|p|pre|'
            . 'section|table|td|th|tr|ul';
        $text = preg_replace('~<(?:/?(?:' . $blocks . '))\b[^>]*>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', files::remove_placeholders($text)));
    }

    /**
     * Checks the definition of a file field: "accept" (required), "maxfiles" and "maxbytes"
     *
     * @param \stdClass $field
     * @return string|null null if the definition is valid, otherwise the error
     */
    public static function check_file_definition(\stdClass $field): ?string {
        $accept = $field->accept ?? null;
        $valid = is_array($accept) && $accept;
        foreach ($valid ? $accept : [] as $type) {
            $valid = $valid && is_string($type) && trim($type) !== '';
        }
        if (!$valid) {
            return '"accept" must be a list of file types, such as ["web_image"], ["web_audio"], ["web_video"], ' .
                '["document"] or ["*"] for any file.';
        }
        if ($unknown = (new \core_form\filetypes_util())->get_unknown_file_types($accept)) {
            return 'unknown file types in "accept": ' . implode(', ', $unknown) . '.';
        }
        $maxfiles = $field->maxfiles ?? 1;
        if (!is_int($maxfiles) || $maxfiles < 1 || $maxfiles > self::MAXFILES_MAX) {
            return '"maxfiles" must be a whole number from 1 to ' . self::MAXFILES_MAX . '.';
        }
        if (property_exists($field, 'maxbytes') && (!is_int($field->maxbytes) || $field->maxbytes < 1)) {
            return '"maxbytes" must be a whole number of bytes, greater than 0.';
        }
        return null;
    }

    /**
     * The extensions that a file field accepts, for the accept attribute of a file input
     *
     * @param \stdClass $field a valid file field
     * @return string the extensions joined with commas, such as ".jpg,.png"; empty if any file is accepted
     */
    public static function get_accept(\stdClass $field): string {
        $util = new \core_form\filetypes_util();
        if (in_array('*', $util->normalize_file_types($field->accept), true)) {
            return '';
        }
        return implode(',', $util->expand($field->accept));
    }

    /**
     * Maximum number of files in a file field
     *
     * @param \stdClass $field a valid file field
     * @return int
     */
    public static function get_maxfiles(\stdClass $field): int {
        return $field->maxfiles ?? 1;
    }

    /**
     * Maximum size of a file in a file field
     *
     * @param \stdClass $field a valid file field
     * @param int $limit the limit of the site and the course, see get_max_upload_file_size()
     * @return int the smaller of the limit of the field, if it has one, and the given limit, in bytes
     */
    public static function get_maxbytes(\stdClass $field, int $limit): int {
        return isset($field->maxbytes) && ($limit <= 0 || $field->maxbytes < $limit) ? $field->maxbytes : $limit;
    }

    /**
     * Parses the value of a file field: a list of files, each with its filename, and with its draftid when it was
     * just uploaded
     *
     * Other keys of a file, such as the url that the app was given, are ignored.
     *
     * @param mixed $value
     * @return array[]|null the files, each ['filename' => string, 'draftid' => int] or ['filename' => string], a kept
     *     file listed once; null if the value is not such a list
     */
    public static function parse_files(mixed $value): ?array {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $files = [];
        $kept = [];
        foreach ($value as $file) {
            $filename = is_array($file) ? ($file['filename'] ?? null) : null;
            $draftid = is_array($file) ? ($file['draftid'] ?? null) : null;
            if (!is_string($filename) || $filename === '' || ($draftid !== null && !is_int($draftid))) {
                return null;
            }
            if ($draftid === null && !empty($kept[$filename])) {
                continue;
            }
            $kept[$filename] = $draftid === null;
            $files[] = ['filename' => $filename] + ($draftid === null ? [] : ['draftid' => $draftid]);
        }
        return $files;
    }

    /**
     * Checks an upload to a file field: a draft file of the current user, of an accepted type, within the size limit
     *
     * @param \stdClass $field a valid file field
     * @param array $file an upload, as parse_files() gives it, with its draftid
     * @param int $limit the limit of the site and the course, see get_maxbytes()
     * @param \cm_info|null $cm the activity whose app sent the file, which must have been uploaded there; null for an
     *     import, which takes any draft file of the user who calls the web service
     * @throws \moodle_exception valuefilenotfound, valuefiletype, valuefiletoolarge: a message for the user who chose
     *     the file
     */
    public static function check_draft(\stdClass $field, array $file, int $limit, ?\cm_info $cm): void {
        $draftid = $file['draftid'] ?? 0;
        $draft = $cm ? app_files::get_uploaded_file($cm, $draftid, $file['filename'])
            : app_files::get_draft_file($draftid, $file['filename']);
        if (!$draft) {
            throw new \moodle_exception('valuefilenotfound', 'mod_miniapp', '', $file['filename']);
        }
        if (!(new \core_form\filetypes_util())->is_allowed_file_type($file['filename'], $field->accept)) {
            throw new \moodle_exception('valuefiletype', 'mod_miniapp', '', $file['filename']);
        }
        $maxbytes = self::get_maxbytes($field, $limit);
        if ($maxbytes > 0 && $draft->get_filesize() > $maxbytes) {
            $a = ['filename' => $file['filename'], 'limit' => display_size($maxbytes)];
            throw new \moodle_exception('valuefiletoolarge', 'mod_miniapp', '', $a);
        }
    }
}
