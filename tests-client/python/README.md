# quixam-client

A Python library and command-line client for [Quixam](https://github.com/krulis-martin/quixam). It lets teachers prepare tests locally (as plain text files) and synchronize them with a Quixam instance over its REST API: test templates, test terms, student registrations, and the grading of open answers.

## Installation

```bash
pip install quixam-client
```

The package provides:

- the `quixam` command (also available as `python -m quixam_client`), described below,
- the `quixam_client` library, which can be imported by Python scripts (see [Using the library in Python scripts](#using-the-library-in-python-scripts)).

## Quick start

1. Create a `config.yaml` file in your working directory (see [Configuration](#configuration)).
2. Log in, check your files, preview the changes, and upload them:

```bash
quixam login
quixam upload-template --check-only ./startrek/config.yaml
quixam upload-template --dry-run ./startrek/config.yaml
quixam upload-template ./startrek/config.yaml
quixam sync-terms startrek ./terms.csv
quixam register-students startrek t1234 ./students.csv
```

A test template must be created by a Quixam administrator beforehand. The administrator assigns the **external ID** of the template (`startrek` in the example) and its **owners**; only the owners can modify the template and create terms from it.

In the rest of this document, the names in angle brackets (like `<URL>`) are placeholders for actual values.

## Configuration

The parameters are read from a YAML file. By default, it is `config.yaml` in the working directory (the directory from which `quixam` is executed); another file can be selected by the `--config` option.

```yaml
# Base URL of the Quixam web application.
url: https://quixam.example.com/

# Local login name. If not set, `quixam login` asks for it.
login: user@example.com

# File where the authentication token is stored.
token_file: ./.auth-token

# Your local time zone (IANA name).
timezone: Europe/Prague
```

Every parameter has a command-line option that overrides the value from the file:

| Config key   | Option                | Default         | Description                                                  |
| ------------ | --------------------- | --------------- | ------------------------------------------------------------ |
| `url`        | `--url <URL>`         | (none)          | Base URL of the Quixam instance; required to contact Quixam. |
| `login`      | `--login <NAME>`      | (ask)           | Local login name used by `quixam login`.                     |
| `token_file` | `--token-file <PATH>` | `./.auth-token` | Where the authentication token is stored.                    |
| `timezone`   | `--timezone <NAME>`   | `UTC`           | Time zone for dates without one and for printed dates.       |

Rules:

- The order of precedence is: command-line option, then the config file, then the default.
- The config file is optional. If `config.yaml` does not exist in the working directory, the command still works as long as all parameters it needs are given by options. A missing file named explicitly by `--config` is an error.
- A relative `token_file` in the config file (as well as the default one) is resolved against the directory of the config file. A relative path given by `--token-file` is resolved against the working directory.

## Common options

These options apply to all commands and may be written before or after the command name:

| Option                  | Description                                                                           |
| ----------------------- | ------------------------------------------------------------------------------------- |
| `-c`, `--config <PATH>` | Path to the config file (default: `./config.yaml`).                                   |
| `--check-only`          | Only verify the inputs; do not contact Quixam (see [below](#steps-of-a-command)).     |
| `--dry-run`             | Show what would be done without changing anything (see [below](#steps-of-a-command)). |
| `-q`, `--quiet`         | Print only warnings and errors (see [below](#verbosity)).                             |
| `-v`, `--verbose`       | Print much more detailed output (see [below](#verbosity)).                            |
| `-h`, `--help`          | Show help; `quixam <COMMAND> --help` shows the help of one command.                   |
| `-V`, `--version`       | Show the version of the client.                                                       |

plus one option for each configuration parameter (see the table above).

### Steps of a command

Every command works in three steps, and a step starts only if the previous one found no errors:

1. **Verify the inputs.** The arguments and the input files are loaded and validated. Quixam is not contacted, so neither the `url` nor a token is needed (except for `quixam login`, which verifies that the `url` is set).
2. **Load data from Quixam and plan the changes.** The current state is read from Quixam, the changes are determined, and the command checks that they can be made. Only read-only requests are sent.
3. **Perform the changes.**

The `--check-only` and `--dry-run` options stop the command early:

| Options        | Steps performed | What you get                                       |
| -------------- | --------------- | -------------------------------------------------- |
| `--check-only` | 1               | A report of the problems found in the input files. |
| `--dry-run`    | 1 and 2         | The list of changes that would be made.            |
| (none)         | 1, 2, and 3     | The changes are made.                              |

- The two options cannot be used together.
- With either option, nothing is modified in Quixam and no local file is written. This includes the token file: with `--dry-run`, the stored token is used, but not refreshed.
- Problems in the input files are reported with the file name and the line number (where applicable). They are either **errors** (the command cannot continue) or **warnings** (the command continues, but something is suspicious).

What each step means for a particular command is listed in the [Commands](#commands) section.

### Verbosity

By default, a command prints its progress, the changes it makes (or would make), warnings, and errors.

- With `--quiet`, only warnings and errors are printed. The progress and the lists of changes are not printed; the result is still reported by the exit code.
- With `--verbose`, the output is much more detailed (for example, every processed file and every request sent to Quixam).

The two options cannot be used together.

### Exit codes

- `0` -- success (with `--check-only` or `--dry-run`: no errors were found),
- `1` -- failure (invalid input file, refused or failed operation),
- `2` -- invalid command-line arguments (including `--check-only` together with `--dry-run`, or `--quiet` together with `--verbose`).

## Commands

### `quixam login`

Obtains an authentication token and saves it to the token file.

- If a valid token is already stored, it is refreshed and no credentials are needed.
- Otherwise, the command asks for the login (unless configured) and for the password (not echoed).
- Only **local** Quixam passwords work; external authenticators (like CAS) are not supported.
- All other commands refresh the stored token automatically right before step 2 (unless `--dry-run` is used).
- There is no logout; delete the token file instead.

Steps:

1. Verifies the configuration.
2. Reports whether a stored token exists and whether Quixam still accepts it.
3. Refreshes the token, or asks for the credentials and logs in; saves the token.

### `quixam upload-template <TEMPLATE_YAML>`

Uploads the content of a test template (question groups, questions, and grading) from the local files to Quixam and **overwrites** what is stored there. The transfer is one-way: the local files are the only source, and nothing is downloaded or merged. The external ID of the template is taken from the `id` key of the YAML file.

- Groups and questions are identified by the names of their directories and files. Those that already exist in Quixam are overwritten; the others are created.
- Groups and questions that exist in Quixam but not locally are **removed**.
- If a group selects more questions (`count`) than it contains, a warning is reported and the count is reduced. A group without any questions is an error.

Steps:

1. Verifies the template YAML file and all question files of its groups (see [Test template files](#test-template-files)).
2. Loads the current structure of the template and lists the groups and questions that would be created, overwritten, and removed.
3. Uploads the groups, the questions, and the grading; removes what is no longer present.

### `quixam sync-terms <TEST_ID> <TERMS_CSV>`

Creates and updates the terms of the test template `<TEST_ID>` (external ID) according to a CSV file.

| Option              | Description                                                     |
| ------------------- | --------------------------------------------------------------- |
| `--remove-missing`  | Also remove the terms that exist in Quixam but not in the file. |
| `--separator <SEP>` | Cell separator of the CSV file (default: comma).                |

- Terms are identified by their external IDs; they are created or updated according to the file.
- Terms that exist in Quixam but not in the file are kept, unless `--remove-missing` is used; then they are **removed**.
- Terms that have already started or were archived are never modified or removed; they are reported as skipped.

Steps:

1. Verifies the CSV file (see [Terms CSV file](#terms-csv-file)).
2. Loads the terms of the template and lists what would happen to each term (add, update, remove, keep, skip).
3. Applies the changes. A failure of one term is reported and the remaining terms are still processed (the command then ends with exit code `1`).

### `quixam register-students <TEST_ID> <TERM_ID> <STUDENTS_CSV>`

Registers students for the term `<TERM_ID>` (external ID) of the test template `<TEST_ID>`, so they can see the term and enroll in it.

| Option              | Description                                      |
| ------------------- | ------------------------------------------------ |
| `--separator <SEP>` | Cell separator of the CSV file (default: comma). |

- The command is incremental: it adds new registrations and updates existing ones; it never removes any (that can be done in the web UI).
- Students do not need to have an account yet; registrations are paired with accounts by the external ID or the email once the accounts are created.
- Students who are already enrolled are skipped, so the command can be used while the test is running.

Steps:

1. Verifies the CSV file (see [Students CSV file](#students-csv-file)).
2. Finds the term, verifies that it has not finished and was not archived, and reports how many students would be registered.
3. Registers the students.

### `quixam download-answers <TEST_ID> <TERM_ID> <OUTPUT_JSON>`

Downloads the answers to open-text questions of a finished term and saves them to a JSON file, so they can be graded outside Quixam (see [Answers JSON file](#answers-json-file)).

Steps:

1. Verifies that the output file can be written.
2. Finds the term, verifies that it has finished, and reports how many answers would be saved.
3. Saves the answers to the output file.

### `quixam grade-answers <ANSWERS_JSON>`

Uploads the grading of open-text answers from a JSON file (the file produced by `download-answers` with the grading added).

- Answers without any grading data are skipped.
- For each answer, the command reports whether the grading was changed or was already the same.

Steps:

1. Verifies the JSON file (see [Answers JSON file](#answers-json-file)).
2. Verifies the access to Quixam and lists the answers that would be graded and those that would be skipped. The existence of the individual answers cannot be verified in advance.
3. Uploads the grading. An answer refused by Quixam (e.g., one with an unknown `id`) is reported and the remaining answers are still processed (the command then ends with exit code `1`).

## Input files

Complete examples of all files are in the [samples](https://github.com/krulis-martin/quixam/tree/main/tests-client/samples) directory of the Quixam repository.

### Test template files

A test template is a directory with one YAML file and one sub-directory for each question group. Every `.md` file in a group directory is one question; hidden files (starting with a dot) are ignored, so they can be used for shared includes.

```yaml
id: <template-external-id>

grading:
  <grade1>: <minimum-points-for-this-grade>
  <grade2>: ...

groups:
  <group-name-1>:
    count: <number-of-questions-selected-from-this-group>
    points: <points-for-each-question>
    pointsPerItem: <points-for-each-item-of-a-question>
  <group-name-2>: ...
```

- `grading` -- grades sorted from the best to the worst with their minimal points (integers). The last threshold may be `null` (anything below the previous threshold). If `grading` is missing, the grading stored in Quixam is left unchanged.
- `groups` -- the names must match the directory names. `count` defaults to 1; `points` defaults to 1 as well (or to 0 if `pointsPerItem` is used). If `pointsPerItem` is missing or zero, a question is graded as entirely correct or wrong for `points` (negative points are awarded for a wrong answer); otherwise `pointsPerItem` is added for each correct item or subtracted for each mistake.

The format of the question files (Markdown with `@` tags) is described in [the question format documentation](https://github.com/krulis-martin/quixam/blob/main/tests-client/samples/README.md).

What is verified:

- **YAML file:** the required keys, numeric values, grading thresholds in descending order, a directory with at least one question for every group, and at least `count` questions in every group (a warning).
- **Question files:** includes and snippets (missing files, cyclic includes, undeclared snippets), known and properly closed tags, exactly one `@question` tag with a known type and valid parameters, a title, and the sections and limits required by the question type (e.g., exactly one correct answer in a `single` question).
- Question types that are not implemented yet (`nums-open`) are rejected.

Two things cannot be verified by the client and are detected only by Quixam during the upload: the regular expressions of `text` questions (PCRE syntax) and the PHP code of `dynamic` questions.

### Terms CSV file

A UTF-8 file with a header line. The cells are separated by commas, unless another separator is set by the `--separator` option. The column names must match exactly; their order is not important.

| Column        | Required    | Description                                                |
| ------------- | ----------- | ---------------------------------------------------------- |
| `externalId`  | yes         | External ID of the term, unique among all terms.           |
| `location`    | recommended | Room, building, or address.                                |
| `scheduledAt` | recommended | Date and time of the term (see below).                     |
| `supervisors` | recommended | Space-separated emails or external IDs of the supervisors. |
| `note_en`     | no          | Note in English.                                           |
| `note_cs`     | no          | Note in Czech.                                             |

Supported formats of `scheduledAt`:

- `2026-03-25 13:42` (ISO-like; seconds are optional, `T` may be used instead of the space),
- `14.3.2026 15:00` (European format),
- `@1774394280` (Unix timestamp).

The first two formats are interpreted in the configured time zone.

What is verified: the header and the required column, a non-empty external ID in every row, no duplicate external IDs, and valid dates.

### Students CSV file

A UTF-8 file with a header line. The cells are separated by commas, unless another separator is set by the `--separator` option. Both columns must be present, and every row must have at least one of the values (both are recommended). Other columns are ignored.

| Column       | Description                                         |
| ------------ | --------------------------------------------------- |
| `externalId` | External ID of the student, unique among all users. |
| `email`      | Email of the student, unique among all users.       |

What is verified: the header and both columns, at least one student, an external ID or an email in every row, and no duplicate external IDs or emails.

### Answers JSON file

A list of objects, one for each answer to an open-text question. `download-answers` fills in:

| Key                                      | Description                                     |
| ---------------------------------------- | ----------------------------------------------- |
| `id`                                     | Identifier of the answered question (required). |
| `userId`                                 | External ID of the student.                     |
| `questionTemplateId`                     | External ID of the question in the template.    |
| `questionEn`, `questionCs`               | Text of the question.                           |
| `answer`                                 | The student's answer.                           |
| `referenceAnswerEn`, `referenceAnswerCs` | Sample correct answer given by the author.      |

For `grade-answers`, add the grading to each object (all keys are optional):

| Key                            | Description                                                             |
| ------------------------------ | ----------------------------------------------------------------------- |
| `correctness`                  | A number from `0.0` (completely wrong) to `1.0` (completely correct).   |
| `evaluationEn`, `evaluationCs` | Evaluation text; saved as a private comment (visible only to teachers). |

What is verified: valid JSON with a list of objects, an `id` in every object, a `correctness` within the range, and textual evaluations.

## Using the library in Python scripts

Everything the `quixam` command does is also available in the `quixam_client` package, which is divided into these modules:

| Module               | Content                                                                                                       |
| -------------------- | ------------------------------------------------------------------------------------------------------------- |
| `api.py`             | Client of the Quixam REST API (`ApiClient`) and the data classes it works with (`Term`, `Answer`, `UserRef`). |
| `parser/`            | Parser of the question files.                                                                                 |
| `adapter/`           | Loading and verification of the input files and their synchronization with Quixam (uses the API and parser).  |
| `helpers/`           | Configuration, token file, console output, localized texts, and loading of CSV and JSON files.                |
| `cli.py`, `login.py` | Implementation of the `quixam` command.                                                                       |

Failures are reported by exceptions. The progress, warnings, and individual errors found in the input files are passed to the standard `logging` module; call `setup_logging(quiet=False, verbose=False)` from `quixam_client.helpers` to print them in the same way as the `quixam` command does.

### API client

The `ApiClient` class is initialized with the base URL of the Quixam instance and an authentication token:

```python
from pathlib import Path

from quixam_client.api import ApiClient
from quixam_client.helpers import load_token

token = load_token(Path(".auth-token"))  # the file created by `quixam login`
api = ApiClient("https://quixam.example.com/", token)

for term in api.get_terms("startrek"):
    print(term.external_id, term.location, term.scheduled_at)
```

- If you do not have a token, create the client without it and call `api.login(login, password)`. The client then uses the issued token.
- `api.refresh_token()` replaces the current token with a new one. The client does not store tokens in any file; use `save_token(path, api.token)` from `quixam_client.helpers` to do that.
- Each of the other methods performs one API call (e.g., `get_test_structure`, `add_question`, `add_term`, `register_users`, or `grade_answer`). If the call fails, `ApiError` is raised; its `status` attribute holds the HTTP status code (`None` if Quixam has not responded).

### Parser

The `Parser` class converts a question file to a `ParsedQuestion` object. It also processes the includes, snippets, and comments in the file.

```python
from quixam_client.parser import Parser, ParserError

try:
    question = Parser().parse_file("startrek/names/picard.md")
except ParserError as error:
    print(error)  # the message refers to the file and the line
else:
    print(question.type, question.parameters)
    print(question.title["en"])
    for index, answer in enumerate(question.answers):
        print("correct:" if index in question.correct else "wrong:", answer["en"])
```

- Localized texts (the title, the text, the answers, and the items) are used like dictionaries indexed by the locales (`en` and `cs`). A locale without any text is left out.
- The parser verifies only the syntax. Whether the parameters and sections match the type of the question is verified by the adapter (see `load_question` below).
- Warnings are discarded by default. Use `Parser(reporter=LoggerReporter())` to pass them to the `logging` module (both classes are in `quixam_client.parser`).

### Adapter

The adapter connects the local files with the API. The commands described above (except for `quixam login`) are only thin wrappers of its classes and functions. The most important ones, which can be imported directly from `quixam_client.adapter`, are:

| Classes and functions                                            | Exception      | Description                                                                           |
| ---------------------------------------------------------------- | -------------- | ------------------------------------------------------------------------------------- |
| `Test.load`, `Test.verify`, `Test.upload`                        | `TestError`    | Load a test template, verify its questions, and upload it.                            |
| `Term.load_terms`, `sync_terms`                                  | `TermError`    | Load terms from a CSV file and synchronize them with Quixam.                          |
| `Student.load_students`, `register_students`                     | `StudentError` | Load students from a CSV file and register them for a term.                           |
| `download_answers`, `GradedAnswer.load_answers`, `grade_answers` | `AnswerError`  | Download the answers of a term, load their grading from a JSON file, and upload it.   |
| `load_question`                                                  | `TestError`    | Parse and verify one question file and prepare the data for `ApiClient.add_question`. |

The functions that communicate with Quixam take an `ApiClient` object as their argument and may also raise `ApiError`. Those that make changes have the `dry_run` parameter, which corresponds to the `--dry-run` option.

The following script creates and updates the terms of a test template in the same way as `quixam sync-terms startrek ./terms.csv`:

```python
import sys
from pathlib import Path

from quixam_client.adapter import Term, TermError, sync_terms
from quixam_client.api import ApiClient, ApiError
from quixam_client.helpers import ConfigError, load_config, load_token, setup_logging

setup_logging(quiet=False, verbose=False)

try:
    config = load_config()  # reads ./config.yaml, which must contain the url
    api = ApiClient(config.url, load_token(config.token_file))

    # load and verify the local file (Quixam is not contacted)
    terms = Term.load_terms(Path("terms.csv"), config.timezone)

    # compare the terms with those in Quixam and make the changes
    sync_terms(api, "startrek", terms, dry_run=False, remove=False)
except (ApiError, ConfigError, TermError) as error:
    sys.exit(f"Error: {error}")
```

- Unlike the command, the script does not refresh the stored token, so the token must still be valid (use `quixam login` to get a new one).
- `remove=True` corresponds to the `--remove-missing` option.
- The terms do not have to come from a file; you can also create the `Term` objects directly, e.g., `Term(external_id="t1234", location="Aula #1")`. If you set `scheduled_at`, it must be a time-zone aware `datetime`.
- Do not confuse this class with `quixam_client.api.Term`, which represents a term stored in Quixam (as returned by `ApiClient.get_terms`).

More information can be found in the docstrings of the classes and functions.

## License

MIT
