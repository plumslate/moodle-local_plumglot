# Privacy notice – Plumglot course translator (local_plumglot)

Last updated: 23 December 2026

This notice explains how the Moodle plugin "Plumglot – course translator"
(`local_plumglot`), published by Plum Slate Studio, handles personal data.

## Who is responsible

Plumglot runs inside your own Moodle site. Plum Slate Studio does not run any
service for it and receives no data from sites that use it: the plugin has no
tracking, no usage statistics and no connection to the publisher. The
organisation that runs the Moodle site is responsible for the data processed
there, including the data sent to the AI provider it has chosen.

## What the plugin stores on your site

For each translation job:

- the course, the target language, the name of the new course and the
  settings chosen on the start page (way of addressing learners, glossary, instructions);
- the id of the user who started the job, and the times it was created and
  changed;
- the texts of the course and their translations, for review;
- in the translation report, which user ticked off an item.

A working copy of the course (its texts, H5P packages and subtitles, without
user data) is kept in the site's data folder until the job is deleted.
Uninstalling the plugin deletes all of this. Translated courses are ordinary
Moodle courses and stay.

## What is sent to the AI provider

Plumglot uses Moodle's AI subsystem and the provider that the site administrator
has set up there (for example OpenAI, Azure OpenAI, Anthropic or Gemini). It
sends:

- the course texts to translate (texts written by teachers and course
  designers, such as page content, quiz questions and H5P texts), with
  instructions such as the language, the glossary and your own instructions;
- through Moodle's AI subsystem, a code (hash) that stands for the user who
  started the job, as Moodle does for every AI request. It contains no name,
  email address or Moodle user id. Moodle's own AI usage log, on your site,
  records the user id.

The course copy is made without learners, so submissions, attempts, grades,
forum posts and other learner data are not sent. If course texts themselves
contain personal data, those texts are sent like any other text. The AI
provider's own terms and privacy policy apply to what it receives.

## Your rights

Moodle's privacy tools (Data privacy → Data requests) cover Plumglot: a user's
jobs and ticks can be exported, and on deletion the user's id is removed
from the jobs while the translated content stays. For requests, contact the
administrator of your Moodle site.

## Contact

Questions about the plugin: Plum Slate Studio, plumslate.studio@gmail.com.
