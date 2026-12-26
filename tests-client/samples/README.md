# The format of the question files

Each **question** template is stored in a separate file, located in the directory corresponding to its **question group**. The files use Markdown syntax with extra tags described below, which contain meta information for the test generation system. All files must be encoded in UTF-8.

Each piece of meta information in the files has the form `@metacmd <options>` and appears at the beginning of a separate line (the line contains only the meta tag, optionally its parameters, and nothing else). Like HTML tags, some of them can form block pairs `@tag` - `@/tag`. The main content must be inside a section block which is enclosed in one of the block tags (`@title`, `@text`, `@correct`, `@wrong`, `@item`, `@code`). Lines without meta tags located outside the main blocks are ignored completely.

There is no escaping rule for `@`, but the meta tags must be placed at the beginning of a line (no whitespace before them). When a `@` needs to be used in a text, prefix it with a whitespace, or warp it in a code block (using Markdown syntax).

### Setting the type of the @question

The question type specifier must appear in the file **exactly once**. The recommended position is at the very beginning of the file, but it may be located anywhere. The possible variants are:

- `@question single` _gen-answers_ (Single best answer question) It expects exactly one `@correct` and multiple `@wrong` elements for generating answer options. The _gen-answers_ parameter determines how many answer options are offered to the student when the question template is instantiated.
- `@question multi` _gen-answers_ (Multi-choice question) It expects a sequence of answers in any combination of `@correct` and `@wrong`; the _gen-answers_ parameter determines how many answer options are offered to the student when the question template is instantiated.
- `@question num` _number_ (Numeric question) A question where the result is a single number (integer). The _number_ is the correct answer.
- `@question nums` _list of numeric results_ (Numeric sequence question) Similar to the numeric question, but the result is an ordered list of numbers (integers). The numbers are separated by spaces.
- `@question nums-open` _min_ _max_ (Open numeric sequence question) Similar to a numeric question, but it requires manual grading. The _min_ and _max_ parameters determine how many numbers the answer should contain (the student must provide at least _min_ numbers and at most _max_ numbers). If only one number is given, it is interpreted as both _min_ and _max_ (i.e., it sets the exact number of required numbers in the answer).
- `@question order` _min_ _max_ (Ordered multi-choice question) Similar to the multi-choice question, but the user needs to select (drag and drop) the correct items and put them in the right order. The items are specified using special `@item` sections. The _min_-_max_ range is used to determine how many items are offered to the user when the question is instantiated.
- `@question text` _maxlen_ _regex_ (Text question) A question where the result is a text string. The _maxlen_ parameter defines the maximum allowed length of the answer string (it must not exceed 65000). The _regex_ parameter defines a regular expression that the answer must match (in [PCRE syntax](https://www.php.net/manual/en/reference.pcre.pattern.syntax.php)). If the regex is empty, the answer must be validated by the teacher manually (i.e., it is an open question).
- `@question dynamic` (Dynamically generated question) This question type has no parameters; the body may contain only the `@title`, `@text`, and `@code` blocks. It is a special question that contains imperative PHP code, which is executed on instantiation and generates the question itself.

The numeric parameters of `num` and `nums` questions can be written in decimal, hexadecimal (with the C-style prefix `0x`), or binary (with the prefix `0b`) format. The encoding is not relevant; students can answer in any base they like.

All questions should have a name (title) and text. Single and multi-choice (including ordered) questions also have answer options specified in additional blocks. These blocks are explained below.

### Name of the question

The name of the question is in the `@title` block. It is recommended to place this block right after the `@question` tag, but it may be located anywhere in the file. The content may use language (translation) variants (see below).

Example:

```
@title
Technological names
@/title
```

### Question text

The main question text is in the `@text` block. It is recommended to place this block right after the `@title` block, but it may be located anywhere in the file. The content may use language (translation) variants (see below).

Example:

```
@text
@en
What is the origin of the name "Bluetooth" that refers to the wireless technology standard for exchanging data over short distances?
@cs
Jaký je původ názvu "Bluetooth", který se vztahuje k bezdrátové technologii pro výměnu dat na krátké vzdálenosti?
@/text
```

### Answer options

There may be several different kinds of answer options, depending on the question type. Each is represented by a block starting with a special tag. The content may use language (translation) variants (see below).

- `@correct` - beginning of a correct answer option text
- `@wrong` - beginning of an incorrect answer option text
- `@else` - a mutually exclusive answer used to pair correct and incorrect options (only one of them will be offered to the user in the question)

The `@else` tag is useful only in the case of multi-choice questions, where an arbitrary sub-selection of correct answer options is used when the question is generated. In single best answer questions, the correct answer must always be present, so it makes no sense to pair it with a mutually exclusive wrong answer (which would never be selected).

The `@else` tag can be used only in a sequence `@correct` --- `@else` --- `@/wrong`, the `@/wrong` closing tag is here to emphasize that the else basically ended the correct block and opened an associated wrong block.

Examples:

```
@correct
This is the correct answer (select me!)
@/correct

@wrong
This is not the correct answer (don't select me!)
@/wrong

@correct
Good answer.
@else
Bad answer.
@/wrong
```

Although the answer options are mainly intended for single and multi-choice questions, the `@correct` section may be used in open-text questions as well. In such a case, it should contain an example of a correct (sample) answer where the author specifies the focus or depth of the expected response. These correct answers are not used for grading, and they are only visible to teachers.

### Items for ordered multi-choice (drag'n'drop) questions

All answer options are specified using `@item` tags instead of `@correct`/`@wrong` tags (and, unlike the previous types, they do not support `@else`). Additionally, the opening `@item` tag may take up to three parameters:

`@item [ <correct-order> [ <flags> ] [ <group> ] ]`

- _correct-order_ is either a number (used to determine whether the selected items are in the correct order) or the `null` literal if the item should not be selected (i.e., it represents an incorrect answer option). The default value is `null` if no parameters are given. Multiple items may have the same correct-order number; in that case, their relative order is irrelevant (the student may place them in any order relative to each other).
- _flags_ are encoded as a sequence of characters (no whitespace); each character represents one flag:
  - `!` stands for _mandatory_ (this item is always present among the options when the question template is instantiated)
  - `+` stands for _preselected_ (if present in the question instance, the item is preselected in the initial answer as a suggestion for the user)
- _group_ is a string identifier referring to a group to which the item belongs. The purpose of a group is to indicate that some items should be selected together (an entire group is either added or not added when the question is instantiated). Group identifiers must not consist solely of flag characters (so we can distinguish whether `<flags>` are present during parsing) -- e.g., `!+` is a bad group identifier, while `!a+` is fine.

### Language variants

In the textual blocks (`@title`, `@text`, `@correct`, `@wrong`, `@item`), the text can be localized. Users may switch between languages during the test; only the selected translation is displayed. We support English (`en`) and Czech (`cs`) at the moment. Text/Markdown outside a localized section is added to all localizations.

The tags `@en` and `@cs` start a localized section in the corresponding language. A localized section ends implicitly when another localized section is opened or when the enclosing text block is closed. You may also terminate an open localized section explicitly with the `@/en` or `@/cs` tag (after which a non-localized section follows).

Example:

```
@text
@en
What is the origin of the name
@cs
Jaký je původ názvu
@/cs
"Bluetooth"?
@/text
```

This will render in English as

```
What is the origin of the name
"Bluetooth"?
```

and in Czech as

```
Jaký je původ názvu
"Bluetooth"?
```

Note that the text is in Markdown, so the line break will be ignored once rendered into HTML for visualization.

### Preprocessor

To prevent text duplication and to allow modularization of the question templates, we have a simple text preprocessor integrated into the question parser. The preprocessor has two functions: file includes (similar to their counterparts in C) and text snippets (like trivial C macros that can be defined and pasted).

`@include <path>` inserts a file in the same way as the C preprocessor (i.e., it replaces the include directive with the contents of the included file). The `<path>` is a relative or absolute path to the included file and must not contain any whitespace. Relative paths are resolved using the parent file's directory as the base path. Includes may be nested, but they must not form a cycle (there is no prevention mechanism like header guards or `#pragma once`). Content parsing and validation are performed **after** preprocessing, so the included content does not have to be valid on its own (e.g., it is fine to insert one file containing an opening tag and another file containing the corresponding closing tag).

A **snippet** is a piece of text that can be pasted into various places in the text. It is useful for repeated content (for example, common instructions that are repeated in every question from one group). Like a macro, a snippet is substituted before the subsequent parsing of the file content (so it may contain arbitrary `@` directives, except nested snippet declarations and includes).

The snippet is wrapped in a `@snippet` block; the opening tag must be given a unique snippet identifier. The snippet is inserted into the text using the `@paste <snippet-id>` tag. A snippet must be declared before it is used.

Example:

```
@snippet instructions-1
Try to answer this question as accurately as you can.
@/snippet
```

And then somewhere else in the file (or in another file where the snippet declaration is included):

```
@text
...
@paste instructions-1
@/text
```

### Comments

Anything located between the `@comment` and `@/comment` tags is ignored completely. If `@/comment` is missing, everything up to the end of the file is commented out (that is, processing does not continue any further, even if the file is, for example, included in another file).

### Dynamic questions

Questions of type `dynamic` do not have a list of answers. Instead, they should contain _code_ (inside the `@code` block) that generates the question itself. This code imperatively specifies the question type (`single`, `multi`, `num`, ...). The code is written in PHP and is interpreted entirely in the context of a method that is executed on an instance of a special class. This class already provides certain protected methods that serve as an interface for modifying text, adding answers, and so on. In the code, it is possible to use only these API methods and basic internal PHP functions (for working with arrays, strings, numbers, ...). Functions and classes for working with files, databases, network APIs, and so on are not available.

The wrapper class provides the following methods for the code (these are `protected` methods of the [`DynamicQuestionBase` class](../../app/Helpers/DynamicQuestionBase.php)):

- `init(string $type): IQuestion` Creates an instance of a class that implements the `IQuestion` interface. The classes are identified by strings stored in their `TYPE` constants:
  - `'single'` for single best answer questions (`QuestionSingle` class)
  - `'multi'` for multi-choice questions (`QuestionMulti` class)
  - `'numeric'` for numeric questions (`QuestionNumeric` class), which implements the `num`, `nums`, and `nums-open` question variants (clarification: question **variants** `num`, `nums`, and `nums-open` are used in the input files, `numeric` is the type used internally in Quixam, so `numeric` should be passed to the `init` method)
  - `'order'` for ordered multi-choice questions (`QuestionOrder` class)
  - `'text'` for text questions (`QuestionText` class)

- `setText(string $text, $locales = ['en', 'cs']): void` Sets (overrides) the question text (Markdown) for the given locales.
- `appendText(string $text, $locales = ['en', 'cs']): void` Appends the given text (Markdown) to the existing question text for the given locales.
- `replaceText($search, $replace, $locales = ['en', 'cs'], bool $preg = false): void` Replaces occurrences of the search string with the replacement string in the question text for the given locales. If `$preg` is `true`, the search string is treated as a regular expression (in [PCRE syntax](https://www.php.net/manual/en/reference.pcre.pattern.syntax.php)) and the replacement string can contain backreferences.
- `random(int $min = 0, $max = null)` Generates a random integer between the given bounds (inclusive). This random generator is bound to the random seed that is set at the moment of question instantiation. Using this generator is recommended to ensure deterministic behavior for debugging while still providing variability in the generated questions for different students.
- `shuffleArray(array &$array)` Shuffles the given array in place. Like the `random` method, it is bound to the fixed random seed.

A recommended way to prepare the text is to use the `@text` block (outside the `@code` block) to create a template with placeholders. You may use any placeholder format you like (e.g., `{{placeholder}}` or `#PLACEHOLDER#`), preferably one that is unlikely to appear in the text itself. Then, in the code block, you can generate the question and replace the placeholders with the generated content (such as actual numeric values) using the `replaceText` method. With the help of regular expressions, you may even remove unwanted parts between two placeholders.

The question parameters and correct answers need to be set via the object provided by the `init` method. For that, you need to study the methods of the aforementioned implementations of the `IQuestion` interface. A simple example of a numeric question is provided in the [startrek/warp/time-calc.md](startrek/warp/time-calc.md) file. The part in the `@code` block that generates the question is as follows:

```php
    $question = $this->init('numeric');   // creates an instance of the QuestionNumeric class
    // this is just an API sample, the actual values are usually computed from the parameters, that should be injected into the question text
    $question->setLimits(1, 1);           // how many numbers are expected in the answer (min, max)
    $question->setCorrectAnswer([ 42 ]);  // inject the calculated time as the correct answer
```

Finally, let us note that the _code_ is expected to be simple, so you may not declare classes or functions in it. However, should you need to use functions, you may declare them as anonymous functions (i.e., the PHP version of lambdas) and assign them to variables:

```php
    $myFunc = function($param) {
        // do something with $param
        return $result;
    };
```

The function can then be called using variable dereference syntax (`$myFunc($arg)`). This is a slight inconvenience, but it is sufficient for simple helper functions that may be needed in the code.
