# Plumglot – course translator (local_plumglot)

A Moodle 4.5 and 5.3 local plugin that makes a translated copy of a course. It covers
everything learners read: course and section texts, activities and resources,
the question bank (quiz questions and shared question banks, including Cloze and drag-and-drop questions), text blocks,
grade items, and H5P content (both `mod_h5pactivity` and `mod_hvp`).

It works with Moodle's own AI subsystem. In the simplest case, all you need is
an API key from an AI provider such as OpenAI.

The original course is never changed. The translation is restored as a **new,
hidden course**, so you can check it before learners see it.

## How it works (for managers)

1. In a course, open **More → Translate course**.
2. Pick the target language. The new course name and short name are filled in
   for you (the short name avoids names already in use).
3. Optional: under **More options**, choose how to address learners
   (formal/informal), add a glossary (one term per line, `term = translation`,
   or just `term` to keep it untranslated), write instructions for the
   translation in your own words, and show Moodle's menus in the new language.
4. Click **Continue**. A progress page shows the steps
   (copy → find texts → translate → review → create course). You can close it;
   the work runs in the background.
5. **Estimate**: once the texts are found, Plumglot shows how many texts, words
   and requests the translation takes, a range of tokens and, if prices are
   set, of the cost. Click **Start translating** or **Cancel**.
6. **Create the course** right away, or **check the translations** first.
   Checking shows the texts that may have a problem one after another: original
   and translation side by side, with the reason in plain words. For each:
   **Keep as it is**, **Edit** or **Translate again** (keys G, E, T; → to skip,
   Z to undo). **Show all texts** lists everything by part of the course.
   Changes are saved at once.
7. The new course is hidden from learners.
8. **Finish the course**: the list shows what stays in the original language
   (pictures, videos, links and so on). Replace what learners need in their
   language and mark it as **Done**; **Ignore** the rest, one by one or all of
   an activity at once. In the new course the list is under *More >
   Translation to-do list*. When nothing is left, **Show the course to
   learners**.

A site setting ("Stop after translating") lets Plumglot create the course without
stopping at step 6.

### Good to know

- **Shared question banks.** Questions the course uses from shared banks (site
  and category banks on Moodle 4.5, question banks in other courses on 5.x) are
  copied into the new course and translated there. The shared banks are not
  changed, and questions of those banks that the course does not use are left
  out. A category that random questions draw from is copied whole.
- **Updating a translated course** replaces its content.
  Work done directly in that course is lost, and what was marked as done goes
  back on the to-do list; ignored items stay ignored.
  Enrolments and groups stay, but submissions, attempts, grades, completion and
  forum posts in the translated course are deleted. If there is such data,
  Plumglot lists it and asks again before updating.
- **Busy AI service.** A failed request is tried again after 10, 30 and 60
  seconds. Texts that still fail are marked on the review page, with a button
  to translate them again.
- **Very long texts** (over about 6 KB) are cut between paragraphs, translated
  part by part and joined again.
- **Enrolment methods** are not copied (the new course gets the site
  defaults); the report lists the ones to set up again.
- **Large courses.** Videos, pictures and other files are not copied: the
  new course gets its own file records that share the stored content with the
  original, as Moodle's own course copy does. Only H5P packages and subtitles
  are read and written again in their translated form. Learners of the new
  course see all files, also after the original course is deleted. Measured
  on an 11 GB course (8 videos, a 1 GB H5P package with video, a 1 GB SCORM
  package): 50 seconds without the AI requests, about 60 MB of memory, and
  2 GB of extra disk (the translated H5P package). Before starting, Plumglot
  checks that there is room for the translated H5P packages.
- The working copy of each translation (the course texts, H5P packages and
  subtitles, without other files) is kept in the Moodle data folder
  (`local_plumglot/`) until the job is deleted.
- **SCORM packages (experimental, off by default).** An administrator can allow
  translating packages made with Articulate Rise 360; it is then still a choice
  for each translation. Only texts, labels, the language code and the title are
  replaced. Other packages, Rise packages with several languages and packages
  that fail a check stay as they are, and the report says why. Text in pictures,
  code blocks and Storyline blocks is not translated. Try every translated
  package as a learner before you use it. Not tested with right-to-left
  languages.
- **Instructions for the translation.** An optional field on the start page,
  with a site default in the plugin settings, adds your own wishes to the
  instructions, for example "Use Latin American Spanish". The rules that keep
  HTML, H5P and quiz formats intact always come first.
- **The report** lists what stays in the original language: pictures (as
  thumbnails, with their place in the H5P content or their alternative text;
  pictures marked as decorative in a folded group of their own), videos,
  documents, links to other sites, custom course fields and text fields of
  add-on activities that Plumglot does not know. Before the course is created you
  can ignore what needs no work; afterwards you mark what you have done.
- **Costs.** Plumglot counts the requests and the tokens the AI service reports
  for each translation, and shows them next to the estimate. With prices per
  million tokens set in the plugin settings, it shows the cost too.
  *Course translations* sums this up per course, with a CSV download. On
  Moodle 4.5 the model name is taken from the provider's settings.
- **Add-on activities.** Activities that can be backed up are translated like
  Moodle's own: names, descriptions and their text fields. For
  mod_questionnaire the question names stay as they are (reports use them);
  question texts, choices, feedback and section texts are translated.
  Activities without backup support are listed in the report.
- **Uninstalling** removes Plumglot's jobs, reports and working copies. Translated
  courses are ordinary Moodle courses and keep working, H5P and quizzes
  included; only the card and the menu item *Translation to-do list* go away. A local
  plugin cannot be switched off; to stop people from using it, remove the
  capabilities `local/plumglot:translate` and `local/plumglot:viewreport` from their
  roles.

## What is not translated

Forum posts and other learner data, text inside images and videos, file names,
and the H5P library UI strings that come from the H5P library itself. The
report lists every picture, video, audio and document by file name, also those
packed inside H5P packages, and links that still point to other places on the
site, so they can be replaced by hand.

## Requirements

- Moodle 4.5 to 5.3 (tested on 4.5 and 5.3), from the same code, so a site can
  upgrade without changing the plugin.
- PostgreSQL, MySQL or MariaDB (tested on PostgreSQL 16/17, MySQL 8.0 and MariaDB 10.11).
- PHP with the `zip` extension (standard for Moodle).
- An AI provider set up in Moodle's AI subsystem (see below). Plumglot does not
  talk to any AI service itself and stores no API keys.

## Installation

1. Install the zip via *Site administration → Plugins → Install plugins*, or
   put the plugin folder in `local/plumglot` (Moodle 4.5) or `public/local/plumglot`
   (Moodle 5.x).
2. Visit *Site administration → Notifications* to finish the install.
3. Set up the AI service (next section).
4. Cron is optional. While the progress page is open, the page runs the
   translation itself; if it is closed, the queued ad-hoc task finishes the job
   on the next cron run.

Capabilities: `local/plumglot:translate` (start translations) and
`local/plumglot:viewreport` (see the translation report in the new course). Both
are given to managers by default. Starting a translation also needs
`moodle/backup:backupcourse` in the course and `moodle/course:create` in the
target category.

## Setting up the AI service

Plumglot sends the course texts to the AI provider that your site has set up in
Moodle's AI subsystem, through its **Generate text** action.

1. *Site administration → General → AI → AI providers*: add and enable a
   provider, for example OpenAI, Azure OpenAI, Anthropic, Gemini, AWS Bedrock
   or Ollama. Enter its API key or endpoint there.
2. In the provider's settings, check that the **Generate text** action is
   enabled, and check its **AI model**. Moodle may preset an old model. For
   OpenAI it presets `gpt-4o`, which OpenAI shuts down on 14 January 2027, so
   enter a current model instead. If a limit for the output tokens is set, make
   it at least 8000, or lower Plumglot's **Texts per request**.
3. *Site administration → General → AI → AI placements*: nothing to do; Plumglot
   calls the action directly.
4. *Site administration → Plugins → Local plugins → Plumglot – course
   translator*: keep the **Translation engine** on **Moodle AI**. **Test mode** needs no AI: it
   wraps every text in ⟪ ⟫ so you can try the whole flow safely.

A fast, low-cost model is enough for translation. Every request appears in
Moodle's AI usage log. Your AI provider's terms and costs apply.

Other settings:

- **Instructions for the translation**: a default for the optional field on the
  start page.
- **Site glossary**: terms for every translation, `term = translation` or just
  `term` to keep it; a line such as `[de]` starts the terms for one language
  (its variants such as `de_wp` included). A translation's own glossary wins.
- **Allowed target languages**: codes such as `de, fr, es`; empty allows all.
- **Defaults** for the way of addressing learners, "review first" and setting
  the course language.
- **Costs**: prices per million tokens sent and received, the currency, and
  whether to show the estimate before translating.
- **Texts per request**: default 40.

Every translation is checked automatically: HTML tags, links and images,
`@@PLUGINFILE@@` references, `{$a}` and `{mlang}` placeholders, Cloze codes,
drag-and-drop gaps `[[n]]`, H5P markers (`*word*`, `@placeholder`) and
unusually short or long results. Anything suspicious is retried once and, if
still wrong, marked "Please check" on the review page.

## Personal data

- Plumglot sends course content (texts written by teachers and course designers)
  to the AI provider. It does not send learner data: the copy of the course is
  made without users, submissions, attempts, grades or forum posts. Do not use
  it on courses whose texts contain personal data that may not leave your site.
- Plumglot stores, for each translation, who started it, the texts and their
  translations, and who ticked off items in the report. Moodle's privacy tools
  (export and delete of a user's data) cover this. On deletion, the job is kept
  and the user's id is removed from it.
- See [PRIVACY.md](PRIVACY.md) for the privacy notice.

## Admin overview

*Site administration → Courses → Course translations* lists all jobs with their
status, tokens and cost, with a summary per course and a CSV download.

## Status

Beta (0.9.4-beta). What has been tested:

- Automated tests and the whole flow on Moodle 4.5 and 5.3, on PostgreSQL;
  the automated tests also on MySQL 8.0, earlier versions on MariaDB 10.11.
- Translating real courses with a real AI service, and the AI connection with the
  OpenAI and Anthropic providers of Moodle against stand-in servers.
- Translating SCORM packages (experimental) only with a few sample packages and
  without a real AI service.

Try Plumglot on a test site first, and check the translations before learners see
them. Automated tests: `vendor/bin/phpunit --testsuite local_plumglot_testsuite`.

## Help and bug reports

Please use the issue tracker of this repository, or write to
plumslate.studio@gmail.com. Never include learner data or API keys.

## Licence

GNU GPL v3 or later. See [LICENSE](LICENSE). H5P content type semantics in
`semantics/` are MIT licensed, see `thirdpartylibs.xml`.
