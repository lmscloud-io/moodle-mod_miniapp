# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [4.5.2] - 2027-01-01

### Added

- The license file.

### Changed

- A mini app can use only the files that were uploaded in its own activity until they are saved, and no other draft files
  of the user.

## [4.5.1] - 2026-12-16

### Added

- The web service `mod_miniapp_import_submissions` imports the work and the grades of students, for example answers
  collected on paper, with the new capability **mod/miniapp:importsubmissions**.
- The HTML and the backend configuration in the activity settings load the text of a file dropped on them or chosen
  with a link, and have buttons to copy and download their text.

### Changed

- Mini apps load nothing from other servers and send them no requests, unless the administrator turns on
  **Allow external resources**.

## [4.5.0] - 2026-12-11

Initial release.
