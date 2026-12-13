# Changelog

All notable changes to Foliore Web are listed here. Versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.7.3] - 2026-12-13

### Fixed

- **Reopening AI conversations** takes you straight to Covers for a single book or a batch, even after generation finishes. The header and conversation history identify the current or most recent task. The editor keeps the Details form and its chat controls out of view while covers load.

## [1.7.2] - 2026-12-13

### Fixed

- **Reopening an edit in progress** takes you to Covers while the AI works on covers and to Details while it fills in book metadata. This works for one book and for batches. Switching tabs afterwards keeps your choice.

## [1.7.1] - 2026-12-13

### Changed

- **About reads like jacket copy.** The editor, batch tools, library chat and MCP share guidance for vivid, spoiler-free descriptions. Each book gets its own opening and ending, with room for the humour or tension of a story, the argument of a nonfiction work or the range of a collection. Installing the update leaves saved descriptions untouched.

### Fixed

- **Style references keep their endings.** About texts used as examples now fit up to 1,500 characters in full. For longer examples, the AI sees both the beginning and the closing lines.

## [1.7.0] - 2026-12-13

### Added

- **More ways to letter a cover.** Choose style now offers 144 styles and 45 combinations. The 52 new styles include 38 lettering options and 14 choices for composition, medium and colour. Browse all 41 lettering options in four groups.
- **Find or invent a style.** Local search matches names and descriptions across all eight interface languages, related terms, typos and saved combinations. Create combination with AI uses the configured text model and API credits only when you ask for a suggestion. Edit the result, use it once or save it.

### Changed

- **Cover art direction.** Plans show how the title meets the image, how the letters are drawn and how words fit the canvas. The series plan keeps the chosen visual identity across different title lengths. Replanning takes earlier lettering and layouts into account. Review checks the requested interaction and legibility at thumbnail size.

### Fixed

- **Unnumbered covers.** The image prompt leaves the series name out of the cover text when numbering is off, reducing unwanted series headings.

## [1.6.1] - 2026-12-12

### Changed

- **Redo the current one does what is asked to the book's cover.** A request now changes only what it says in the cover the book has (a figure added, a night sky, a larger title), in its own style, and keeps the rest; the cover is redrawn in another style only when styles or covers to follow are chosen, or the request asks for another style. Before, many requests had the cover redrawn anew, which could come out as a different cover. A cover changed this way is kept in its history as drawn by the AI, not as improved.
- **The line explaining Visual unity under the choices shows only on touch screens**; on a computer its tooltip says it.

## [1.6.0] - 2026-12-12

### Added

- **More styles for the covers.** Choose style has 44 more styles, almost twice as many: art movements (Renaissance, Romantic, Arts and Crafts, Cubist, Futurist, Memphis, street art and more), techniques (engraving, ink wash, mosaic, embroidery, marbled paper, cyanotype, comics, manga, pixel art, airbrush and more), moods (dark academia, ethereal, celestial, duotone, earthy, jewel tones) and a new **Composition** category (central emblem, full scene, extreme close-up, silhouette, double exposure, cut-out window, pattern, frame, bands, split, grid, giant type, bird’s-eye view, wide horizon, portrait, still life). There are 16 more ready combinations, 21 in all, such as Contemporary Literary, Old Library, Gothic Engraving, Nouveau Tarot, Botanical Plate, Punk Collage and Old Master Portrait.
- **More ways to keep a series together.** Besides Same collection and Same layout, Visual unity can fix the title and the author's name, only the title or only the author's name in the same type and place, keep the technique, the palette or the frame the same on every cover, or make each cover independent. Only what is chosen is carried from the first cover to the others, and the review checks just that.
- **Volume numbers in a style.** Volumes can be numbered 1, 2, 3, as I, II, III, in words, as Vol. 1, with the series' name, in a badge or as a large number, the same way on every cover of the set; Numbered lets the designer choose, as before.

### Changed

- **Edit with several books opens with every book closed**, instead of the first one open.
- The descriptions of the styles split evenly over their lines, without one word alone on the last.

## [1.5.1] - 2026-12-12

### Fixed

- **The account's menu, and the day a book was read on a computer's book page, open a few pixels under the header's line**, as Organize and the ✦'s list do since 1.5.0, instead of over or right on it.

## [1.5.0] - 2026-12-12

### Changed

- **Editing covers** starts with the current books. Open a cover to view it full size, or use the menu by its title to upload a file or see its history; with one book, the current cover sits among the versions with the same menu. Art direction brings the request, references and settings together. Choose style opens a window to search the styles and combinations by category, each style described in full; the styles in use stay in one line under the request, with Clear beside them, and the eye in the request still has the ideas reviewed before drawing. For a batch, the Sets label says how many covers each request will draw. Once sets arrive, the books and settings fold away so the new covers can be compared and selected. The chosen cover's section is called Prompt, as in a set.
- **Choices look the same everywhere.** Every group of options (Theme, Background, Effort, Quality, Accounts and more in Settings, and the cover editor's) is one joined block with the chosen option filled in brass, and every list (Language, the AI's models, Fetch metadata, the voice's language) has the app's own arrow and the height of a block beside it.
- **Organize** uses the same blocks, with each choice's name in Cormorant; the eleven orders are a list, and Group in stacks is a button of its own that fills when on. Organize and the ✦'s list open a few pixels under the header's line, as the reading options do under the reader's.
- **The reading options** follow suit: each section's choices in one joined block, no lines between the sections, the text's size (A 20 A) at the right of its name, across both columns on a computer, and the switches closer together. Foliore for Kindle 1.4.0 draws its Tт and Settings the same way.

## [1.4.0] - 2026-12-10

### Added

- **Google Gemini, beside OpenAI and Anthropic.** With a Gemini API key (made at aistudio.google.com) in **Settings › AI**, Gemini can fill in the details, research and plan the covers, draw them with Nano Banana (in 2:3, 3:4 or 1:1), answer in the reader's conversation and talk there aloud through Google's Live API, with its own voices to hear before choosing. Each use has its **Provider**, and the covers have an **Image provider**. The models come from the key's own list, the newest by default; when the newest needs Google's paid plan and the key is on the free tier, the newest the key may use takes its place, unless that model was chosen. Answers that searched Google show Google's search suggestions under them, as Google's terms ask.
- **Mark all conversations as read.** While something new is waiting in the AI's conversations, a ✓✓ beside All conversations under the ✦, and in the Conversations page's header, marks them all as read (its tip says so): the ✦'s dot and the dots of the conversations go.

### Changed

- **The API keys in Settings › AI are a list**: OpenAI, Anthropic and Google Gemini, each saying whether a key is saved, with a button that opens a small window (a panel on a phone) to add, change or remove it. The section's opening text went into an "i" beside its title.
- **On a phone or a tablet the filters of Conversations and All covers stay in one line** that scrolls sideways from one edge of the screen to the other, instead of wrapping or stopping at the page's margin.

### Fixed

- **Covers deleted from All covers no longer show as broken images in the conversations.** The pile of a conversation shows the covers it drew that are still kept, and the books' own covers once none is left. Anywhere else, an image that can't be loaded leaves its frame empty instead of showing the browser's broken-image mark.

## [1.3.0] - 2026-12-08

### Added

- **Several covers can be chosen and deleted at once** in All covers and in a book's cover history, as books are chosen in the library: the round marker on a cover under the mouse, a click with Ctrl, Cmd or Shift, or a finger resting on one starts the choosing; Shift chooses a range, Ctrl+A (⌘A) every cover shown and Esc stops. The covers the books use can't be chosen, and Select all leaves them out. On a computer the cover clicked shows beside the list while choosing, to see it larger.
- **Combinations of styles for AI covers.** Style in Edit › Covers opens with Combinations: five ready ones and the account's own, each a few style tags with style notes, used with one click. The tags chosen can be saved as a combination; Edit changes, hides or removes them, and Restore defaults brings the ready ones back. A cover drawn by the AI can be saved as a combination from its art direction, which the AI turns into tags and notes for any book, and the cover conversation saves one when asked.
- **Review the ideas before drawing.** The eye in the request has the art director plan the covers first, for one book or a series, without drawing any: each idea can then be drawn, swapped for another or discarded. While it is on, the button says Plan instead of Generate.
- **The art direction and prompt of each AI cover.** A drawn cover, when chosen, shows its palette in a closed row under the covers. Opened, it has the style tags and notes used, the art director's plan (idea, palette, composition, typography, technique and scene) and the whole prompt sent to the image model, to copy. A series' prompts show each cover's palette too.

### Changed

- **The style tags are in four groups**: Editorial & Era, Movements & Form, Technique & Medium, and Atmosphere & Colour. With Style closed, the tags chosen show under the request in one line, each with an × to take it out.
- **AI covers are planned in more detail and drawn from a cleaner prompt.** The research gives the art director the book's central tension and more, and more varied, things to build on. Each version of one book gets its own full plan (composition, typography, palette with its colours, technique and scene), and the versions differ in subject, composition, lettering and colours at once. The image model gets only that plan and how to draw it, without the lists of clichés to avoid, which pulled the pictures toward them.

## [1.2.1] - 2026-12-08

### Changed

- **On a phone or a tablet, the ends of a page bounce as one piece, on a spring.** The page no longer stretches, which moved the far side of the screen faster than the end it reached and made the covers taller: what is between the header and the bottom bar moves as a whole, goes on at the speed it came with into a spring, and comes back along the same curve. Pulled with a finger it gives less and less; let go, it keeps the finger's speed; caught mid-bounce, it goes on from where it is. The header, the bottom bar and pull to refresh stay as they are.

## [1.2.0] - 2026-12-08

### Added

- **The MCP connector adds covers without using them.** `add_covers` adds images to a book's covers, as Sent, and the book keeps its cover until one is chosen in Edit › Covers or with `use_cover`. It takes public addresses, the images themselves, images attached to the chat in ChatGPT and ZIPs of images, up to 12 at a time. `set_cover` and `replace_file` take a file attached to the chat as well.
- **A link that opens a book's Edit with the panel for a new cover**: `#/book/<id>/cover`. When an assistant can't pass an image it drew itself (ChatGPT keeps those in its own sandbox), `add_covers` gives this link instead, to paste, drop or choose the image there.

### Changed

- **On a tablet held upright, the book in the bottom bar is the computer's size**: 48 px wide and as high as its cover, in Continue reading and on a book's page. The book's page is also the computer's: the line between its two columns in the middle of the page, under the header's diamond and over the book in the bar, and the details clear of the book, fading out as they reach the bar.
- **On a phone or a tablet, a page flung into its top or its end stretches as much as the speed it came with**, as into a spring: a page that arrives slowly hardly stretches, a hard fling stretches the most, softer the faster it goes. Before, almost any fling stretched it all the way. Its speed is also measured over a moment instead of over one step, so that an uneven step no longer makes a slow page look fast.

## [1.1.0] - 2026-12-07

With Foliore for Kindle 1.3.1, whose Statistics also list the most complete series first.

### Added

- **Paste a cover.** In Edit on one book, Ctrl+V of an image (outside the fields), or an image dropped anywhere on Edit, adds it to the book's covers: it joins the options in Covers, already chosen, and Use cover makes it the cover. Upload image opens a panel with the book's name to paste, drop or choose an image; on a phone, Paste and Choose image. With several books, each book's panel takes a paste, and an image dropped on a book's cover becomes its cover. The covers sent stay in the book's cover history as Sent.
- **Import books from a Foliore share link.** The library's + opens Import books: drop books or folders there, choose files, or paste a share link from any Foliore to see its books and import them all into the library. Links from the same server are read directly; another server's only over public HTTPS.

### Changed

- **Find covers looks in the open catalogs first, with no AI and no key.** It shows the covers of the book's editions on Open Library, those in the book's language first, each with its publisher and year. With an AI key, Search with AI then looks for more on the web, and Stop stops it. Without a key, Find covers is in Edit › Covers too.
- **Statistics list the most complete series first**: the largest share of their books read, then the most books read, then a series being read.

### Fixed

- **Find covers can be stopped and closed at any time.** While it searches, its button is Stop; closing it (the ×, Esc, a tap outside, or pulling it down on a phone) stops the search as well. The covers found so far stay, and one can be used before the search ends. The search ends on the server too, where the AI is asked nothing more.
- **On a phone, pulling down a sheet opened over Edit closes only that sheet**, not Edit under it.

## [1.0.1] - 2026-12-07

With Foliore for Kindle 1.1.0, whose Update now shows what a new version brings before it installs.

### Fixed

- **The privacy policy says where the list of versions comes from.** Settings › About › Privacy still said the server asks GitHub's API (api.github.com) for new versions; since 0.35.1 it downloads the latest release's list from github.com and asks the API only when that file can't be had.

## [1.0.0] - 2026-12-07

Foliore Web 1.0, with Foliore for Kindle 1.0. What began as the web side of an Android app is now Foliore itself: a whole library for the browser, on your own server, read on a computer, a tablet, a phone and a jailbroken Kindle. Any 0.x version updates to it from Settings › Updates, as before, and nothing in the library changes on the way.

### Foliore at 1.0

- **Your EPUBs, your way.** Drag books onto the page: the covers, the details and the series come from the files, MOBI and AZW3 become EPUB, and open catalogs fill in what is missing. Search, filters, orders, series in stacks, editing many books at once, Replace EPUB and Clean EPUB, and a 30-day Trash.
- **A reader in the browser.** Pages or scrolling, paper, light and dark, and the same reading options as on the Kindle; the contents, search, bookmarks and notes, a word's meaning from Wiktionary, and the last 20 books kept for reading offline. The place read follows you to every device.
- **An app without a store.** Installed from the browser on a phone, a tablet or a computer, in its own window, with the book being read in the bar at the bottom.
- **Foliore for Kindle.** Connected in Settings › Devices with a six-digit code, it keeps the whole library on the Kindle to read offline; the place read, the stars, Read and Abandoned and the reading time go both ways.
- **Statistics.** The years, days and hours of reading, stars from 1 to 5, and the books read or abandoned.
- **AI, only with your own key.** OpenAI's, and Anthropic's for Claude's writing: the details and the About of many books at once, covers for a whole series or redrawn from the ones you have, conversations about the book being read without spoiling what comes next, in writing or aloud, and about the whole library. An MCP connector lets other assistants work on the library too.
- **For everyone at home.** An account for each person, each library encrypted with its own password; Send to Kindle by email and 7-day links to share a book.
- **On your server, and nothing else.** PHP and SQLite on almost any host, installed by uploading a folder, updated in place with a copy to go back to, and no tracking.

### Added

- **Progress in the reading options: Book or Chapter.** With Book, the reader's footer shows the page among all the book's pages ("Page 34 of 656 · 4%"), as Foliore for Kindle does; with Chapter, the chapter's page and how far into the chapter ("Page 9 of 26 · 34% of the chapter"). To count the book's pages, every chapter is laid out in the background with the same options and window size, a book of 500 printed pages in about two seconds on a computer; until then the pages not counted yet are guessed from their size. The counts are kept in the browser for each book, window size and text options, so the book opens with them the next time. Scrolling keeps showing the chapter, with the book's or the chapter's percent.
- **A progress bar at the page's edge when scrolling.** A thin line for the whole book, with a small mark where each chapter starts and the chapter being read a little darker, the marker where you are and the percent under it, in the footer's type. It shows with the bars and while the book scrolls, and on a computer when the mouse is at the edge. Drag the marker, with the chapter's name beside it, and let go: the book goes there. On a computer a click anywhere on the line does the same. With Progress › Chapter it measures the chapter, without marks. It takes the place of the browser's own scrollbar, which measured only the chapters loaded around you, and turns off under Reading options › Position › Bar.
- **Links as plain text, in the reading options.** Links show like the words around them, without the reader's gold, the underline or the book's own colour, border, bold or italics, in any book and without cleaning its EPUB first. A note's number stays raised, and a link still opens when tapped. Off unless turned on, kept in the browser like the other reading options.
- **The reading line at the foot of the page, as on Foliore for Kindle.** Reading options › Position chooses what it shows: the chapter's name, the page, the percent and a thin bar under them; with all four off there is no line. It stays when the bars are hidden, and a tap on it swaps the book's progress and the chapter's. When scrolling, Bar is the progress bar at the page's edge.

### Changed

- **The reading options look like Foliore for Kindle's Tт, on every device, with the same options.** Each section's name over its choices, which are words with the same space between every two, the one chosen in gold; switches under them; Restore defaults at the end. A panel from the bottom on a phone; on a computer or a tablet, a small window under Tт in two columns, the text's options on the left and the page's on the right. Line spacing and margins are three steps, Tight, Normal and Wide and Narrow, Medium and Wide, as on the Kindle, and the values of the old sliders move to the nearest step. The title and the note at the foot are gone.
- **Use the book's formatting keeps the text size chosen.** The book's type, spacing and colours, at your size; before, the size went back to the browser's.

## [0.36.0] - 2026-12-06

### Added

- **Replace EPUB, at the foot of a book's page.** It takes another edition of the same book, say a well made one for an old public-domain file full of mistakes, and keeps everything done in Foliore: the details, the cover, the stars, the conversations and the marks of reading. The place you left the book and its bookmarks are found again in the new text, by their words, or failing that at the same share of the book; the progress stays. The old file stays in Original files, to download or delete. The new file's cover joins the cover history as the EPUB's cover, and a book without a cover takes it. MOBI and AZW3 files are converted as on import. The same file, or a file that is already another book of the library, is refused.
- **Foliore for Kindle downloads the new file by itself at its next sync**, and from its 0.3.9 opens it where you were. A place it read in the old file, sent later, is not kept, only its reading time.
- **replace_file in the MCP connector**, from a public https address or as base64.
- **Clean EPUB, beside Replace EPUB.** It looks through the book's file and lists what a reader doesn't need or what is broken, each with its count and ticked: links to websites, scripts, embedded fonts, the publisher's font, size and color, chapters that aren't valid XHTML, missing pictures and chapters, broken entries in the contents, the printed book's page numbers, words split at the end of a line, line breaks in the middle of a sentence, runs of empty paragraphs, pictures far larger than a screen and files nothing uses. Untick what should stay, such as the book's own fonts, and the rest is cleaned. Links to notes, italics, bold, centered lines and the indents of poems stay, as do the lines of a poem; pictures are only made smaller, to 2000 pixels on their longest side in their own format, and never the cover. As with Replace EPUB, the details, the cover and where you left off stay, Original files keep the file as it came, and Foliore for Kindle downloads the cleaned file at its next sync.

### Changed

- **Covers with AI start sooner for well-known books.** Before drawing, the AI used to search the web about every book. It now writes about a classic or a widely read book from what it already knows, and searches the web only for a book it is not sure of: a recent one it may not know, an obscure one, or one it might mix up with another. The same with Claude and with OpenAI, and a new conversation still does the research again. The line shown meanwhile says "Researching the book…", without "on the web".
- **More versions bring other ideas.** Asked for more versions, the AI kept coming back to the same image in other colours or framings: it only knew the names of the themes drawn before. It now reads what each one was about, and gives every new version its own central subject, composition and treatment, from another part of the book's world; the research lists several motifs instead of one favourite, and each version is drawn from its theme's own subject. The conversation beside the covers does the same when asked for new versions or sets without saying what they should be.

### Fixed

- **A cover of one book in a series has no volume number.** Drawing covers for one book of a series always put its number on them ("Vol. 3", "III", "Book 3"), while a set of the series left them out unless its option to number the volumes was on. A cover of one book is now numbered only when covers of its series chosen from the library as its look show a number, and then the same way; otherwise it has none, as a set without that option. The same when the book's current cover is redrawn.

## [0.35.2] - 2026-12-06

### Changed

- **The actions for the books chosen take the bottom bar's shape on a computer.** Select all, Edit, Kindle, Share, Read and Delete are each a small icon over its name, as on a phone, in the color of the header's other items; under the pointer they only darken (Delete turns red) instead of turning bold. They take about half the room, keep their names in narrower windows too, and Edit keeps its one word with several books chosen.
- **Select all instead of Select all shown.** It selects every book the library lists with the filters and search in use, not only those on the screen; the name now says so in every language, in the bar, the tip and the keyboard shortcuts.
- **Read, Abandoned and Not read change at once, and nothing moves.** Choosing books, the mark's button now shows its next word as soon as it is clicked, with the books' own marks, instead of waiting for the server and graying every action meanwhile; several clicks in a row go to the server one after the other. On a computer it keeps the room of its widest word, so its word changes without moving the other actions.
- **The tip beside the count shows whole or not at all.** In a narrower window, or in a language with a longer tip, it was cut short, and could cut the count of books chosen too; it now shows only where it fits.
- **The reader's full-screen button gives the book the whole screen on a computer.** It used to hide the reader's own bars only, which a click in the middle of the page already does. It now also puts the browser in full screen, without its tabs and address bar, and becomes Exit full screen while it lasts; Esc, or the browser's own way out, gives the window back and brings the bars with it.
- **The dictionary opens on the book's own language.** A word of an English book now shows its English definition first, then the translation in your language; before, the tab in your language came first. The same with the dictionaries kept for offline use.

### Removed

- **No full-screen button in the reader on a phone or a tablet.** It did the same as a tap in the middle of the page. The system's full screen stays off there, as since 0.34.3.

### Fixed

- **The percent read counts the book's text, not its parts.** Every part of an EPUB (the cover, the copyright page, the dedication, the contents, each chapter) counted the same, so a book with many short pages before its first chapter showed far too much read: a book of 38 parts, seven of them before the prologue, was at 24% a few pages into its second chapter, where it really is at 4%. Each part now weighs as much as its file in the EPUB, as Readium counts it, in the reader's footer, the library's progress and the question about a place read on another device. Foliore for Kindle 0.3.8 counts the same way, so both show the same percent. A book being read shows its new percent once a page is turned.

## [0.35.1] - 2026-12-06

### Fixed

- **Settings › Updates no longer depends on GitHub's API.** GitHub's API answers a server without a token only 60 times an hour, and on shared hosting every site on the same address counts towards that limit, so checking for a new version could fail with "GitHub asks this server to wait". Every release now carries a small `releases.json` with the list of versions, their notes and the SHA-256 of their ZIPs, and the updater reads it from the latest release's download link, which has no such limit. Each download is still checked against its SHA-256 before anything changes. When the latest release has no such file, the updater asks GitHub's API as before.

## [0.35.0] - 2026-12-06

### Changed

- **The header moves with the page between the library and a book.** On a computer, going from the library to a book's page, Library jumped aside to make room for the book's actions, and showed twice for a moment as one header faded into the other. Library now slides to its new place with the page, the library's actions fade out and the book's pop in beside the ✦ one after the other, the ✦ and the account staying where they are; the same the other way back.
- **Library no longer turns bold under the pointer.** In the header on a computer it now only darkens, as the icons beside it do.
- **A larger book in the strip at the bottom on a computer.** The book standing in the middle of the strip (Continue reading, and a book's own on its page) is 48 px wide instead of 32, the strip is a little taller (42 px) and its button a little larger. The button's icon now stands on the line where a book page's details start.
- **A book's details keep clear of the strip on a computer.** They start further right of the page's middle, in line with the icon of the strip's button, and fade out as they reach the strip instead of running behind the book standing in it.

### Fixed

- **Tips in Statistics stay wide enough near the right side of the page.** On a computer, the tip of a book near the right end of Year of publication (and of the other charts) shrank to the room left there, so a title and its author ran one word to a line. A tip is now as wide as its words, up to its usual width, and moves left to stay in view.
- **The place read on a Kindle reaches the server.** Foliore for Kindle before 0.3.4 wrote its reading times as decimals, so the server refused every place, progress and reading time it sent, and the web never knew where a book was left on the Kindle. They are now accepted.

## [0.34.3] - 2026-12-06

### Changed

- **The reader keeps Android's status bar in the installed app.** Since 0.28.0 the first touch in the reader on a phone or tablet hid the status bar and the navigation bar as well, and the browser laid its notice on how to leave the full screen over the page for a few seconds. The reader no longer asks the browser for its full screen: the status bar stays, as it did before, and the reader's own bars still go away and come back with a tap.

## [0.34.2] - 2026-12-06

### Changed

- **A book's page says how it will be read on a phone too.** The book in the middle of the bottom bar said Read for a book not opened yet and for one already read; it now says Start, Continue or Read again, as the strip at the bottom says it on a computer, in words short enough for the five labels of the bar.

## [0.34.1] - 2026-12-06

### Changed

- **Read again starts a book read to its end from the beginning.** On the page of a book already read, Read again (and Read on a phone, the cover and Enter) opened it where it was left, at its last page; it now opens at its start. From then on the book shows Continue reading with how far the new reading went.

### Fixed

- **The book in the strip changes smoothly on a computer.** Going from the library to a book's page, some browsers drew the strip of the screen being left higher than its place for a moment, so the other book's cover and the corner of its button showed over the new ones. And when the two covers had different heights, the rise around them changed height at once. Now the strip being left fades out where it was, and the rise grows or shrinks from one cover's height to the other's while they cross-fade.

## [0.34.0] - 2026-12-06

### Changed

- **On a computer, a book's page reads from the strip at the bottom, as on a phone.** Read no longer stands in the middle of the header: the book itself stands in the middle of the strip, where Continue reading is on the other screens, with Start reading for a book not opened yet, Continue reading and how far it was read for one already started, and Read again for one already read. The header keeps the book's other actions.
- **A book's two columns meet at the page's middle on a computer.** The line between the cover and the details stood a little left of the middle; it now runs exactly under the header's diamond and down to the book in the strip.

## [0.33.2] - 2026-12-06

### Changed

- **The header's ✦ takes its color only while in use.** It is now in the color of the header's other icons, and turns brass while its list or sheet is open or the AI is at work.

### Fixed

- **No background left behind on the header's buttons on a phone or a tablet.** After a tap on Organize, + or any other button of the header, a round background stayed on it until the next tap elsewhere. Now only the icon's color changes while a button is on (Organize open), as on a computer.
- **Back from a book, the library is exactly where it was left.** A book opened while it was only partly on the screen (half under the bottom bar, or at the window's foot) came back centred, with the whole list moved. Coming back from the book that was opened, the list now stays at the very place it was left, on a phone, a tablet and a computer, also after reading it. Only when the arrow keys went on to other books does the library bring the last one into view, as before.
- **Continue reading stays whole while the screen slides back on a computer.** Since 0.32.1, going back from a book to the library, some browsers drew the strip's book cut off and higher than its place, without the Continue reading button, until the page stopped. The strip now holds the rise around the book inside itself while the page slides, so nothing of it is drawn out of place.

## [0.33.1] - 2026-12-06

### Fixed

- **The bottom bar no longer flashes as the screen starts to slide, and its foot stays dark on a phone.** Since 0.33.0, the moment the page started to slide (to a book or back to the library), the bottom bar showed for one frame without its dark tint, only the blurred covers behind it. The tint now leaves the bar only after that frame, when the slide's own glass takes it over. And the lighter line one or two pixels high under the phone's bottom bar while the page slid (since 0.32.1) is gone: the glass of the slide goes a little past the bar's foot, so it reaches the screen's edge.

## [0.33.0] - 2026-12-06

### Changed

- **The year of publication leaves out the decades without books.** One book much older than the rest (a novel from 1864 in a library of the last seventy years) pressed every other year into a corner of the chart. On a computer, the years with books now stand side by side in their decades, each decade named under its middle and marked off from the next, and the decades without any book take no room: two strokes cut the axis where they were. On a phone, a tablet held upright and the Kindle, the chart runs down the screen the same way, a row for each year with books, the decade named beside its middle row.

### Fixed

- **The bottom bar keeps its dark tint while the screen slides.** Since 0.32.1, going back from a book to the library on a computer, the bottom strip was blurred but almost without its dark tint until the page stopped, and on a phone a lighter line one or two pixels high showed under the bottom bar. The tint is now drawn together with the blur, in exactly the same place, while the page slides, and comes back without fading when it stops.

## [0.32.1] - 2026-12-06

### Fixed

- **Library always opens in the installed app, also after an update.** Back in the installed app goes back to the library the app opened on instead of adding it again; when the browser did not carry that step out (as after an update, with history from the old version), the tap on Library did nothing until the app was closed. A step that does not happen now goes as in a browser, a moment later, so Library (and every other Back) always gets there. Likewise, a slide between screens that the browser never starts no longer keeps the screen from changing.
- **A page open during an update changes over to the new version by itself.** A page opened before the server was updated (in the installed app it can stay open for days) went on with the old version's scripts. It now loads again, on the screen being opened, at its next move to another screen once the server answers with another version. After an update from Settings › Updates in the installed app, the page also really loads again: it stayed on the old version, at the first section of Settings.
- **No more scripts of two versions in one page after an update.** The scripts the page starts with were fetched without the version's stamp, so the first time the page opened after an update, the copy kept from the previous version could answer for them while the rest came from the new one. Every script now carries the stamp.
- **The header and the bottom bar stay frosted while the screen slides.** Going from a book back to the library (or from the library to a book), the bars lost their blur for as long as the page slid and showed the covers and the text behind them sharp, then blurred them all at once when it stopped. On a phone or a tablet this happened to the bottom bar with a book in its middle, and on a computer to the header (since its glass goes around the diamond) and to the bottom strip with the book being read. The blur now stays the whole way, around the book's rim and the diamond too.

## [0.32.0] - 2026-12-06

### Changed

- **The reader asks before going back to a place read on another device.** When a phone, a tablet, another computer or the Kindle saved a place behind the page open here (read further here before it came, as on a Kindle read with its Wi-Fi off), the book no longer jumps back to it. A note at the foot says "On your phone you stopped at 42%", with Stay at 58% and Go to 42%, and stays until one is chosen; staying makes this page the newest place for every device. The same happens when the book opens. A place further on still moves the book, as before. Each place saved now records the kind of device it came from.
- **Library in the bottom bar and in the header has the same weight as the other names.** The screen that is open is now marked by the accent color alone, so "Library" (or the account, on its own screens) no longer turns bold on a phone, on a tablet held upright or in the computer's header. The pointer still makes a name in the header bold.
- **The figures at the top of the statistics are centred.** Each number and its words now stand in the middle of their block, and the blocks fill the row evenly, so the row is centred on the page: on a computer, a tablet and a phone.
- **The small diamond under the header is filled with the header's glass.** The diamond in the middle of the header's lower edge hangs halfway below it, and the books scrolling under that half showed through it as through a hole. The header's frosted glass now goes on around it, so the whole diamond is the same surface as the header, in the light and dark themes, on phones, tablets and computers. While books are being chosen or searched on a phone, the header still ends in a plain line.

### Fixed

- **A place saved on another device while the reader was sending its progress is no longer missed.** The reader took that place for one it had already seen and stayed where it was until the next one came.
- **On a computer, the marker and the ✓ of a book stay while the mouse is on its stars.** With Show › Rating, moving the mouse onto the stars at the foot of a cover hid the round marker at its top and the hollow ✓ after its title, as if the mouse had left the book. Everything that can be clicked on a book now shows for as long as the mouse is anywhere on it.
- **On a phone, the header and the bottom bar of Conversations stay put again.** Since 0.25.0, a conversation with a long title (a question to the library, a series with a long name) made the page wider than the screen: the browser let it slide sideways, and the header and the bottom bar slid in and out with the scroll. A long title now ends in "…" before the time, as it did.

## [0.31.0] - 2026-12-05

### Added

- **Each device in Settings › Devices can get a name of its own.** Rename, beside Disconnect, gives it a name of up to 64 characters ("Kindle da sala"), so two Kindles of the same model can be told apart. The device keeps its sign-in and its books. See docs/devices.md.

### Changed

- **Settings › Dictionaries says what the two languages are, and each language has its own definitions.** The row of chips "Definitions in" at the top, which looked like dictionaries already there, is gone. For administrators, a short line under the title says what to do: download the dictionaries in the books' languages and choose the languages their definitions appear in. Each language's line now reads "Definitions in Portuguese and English · 160.7 MB" and opens a box for each language its definitions can be in, with its size: ticking one downloads that dictionary, unticking it takes it out. Add a language opens the language chosen with the same boxes, ticked as the others, and adds the ones ticked; on a phone both are sheets. A language added from the reader's card brings the same definitions, or English when it has none of them.
- **On a computer, the bottom strip puts the book being read in the middle.** The version and the Trash moved to the strip's left, and the book's cover now stands right at the page's centre, with Continue reading after it and its progress running on to the strip's right end, whatever the window's width.

## [0.30.1] - 2026-12-05

### Fixed

- **Redo the current ones works again with covers larger than the standard size.** Since 0.30.0, redrawing a cover in a new style (with style tags, covers to follow or a request such as "more painterly") failed with "Invalid type for 'output_compression'" whenever the book's cover was larger than 1024 × 1536: the JPEG compression went to OpenAI as text instead of a number. Improving a cover as it is was not affected.

## [0.30.0] - 2026-12-05

### Changed

- **On a computer, the book in Continue reading is as wide as Foliore's icon and keeps its cover's shape.** At the left of the bottom strip, the cover is now 32 px wide, right under the icon in the header, and as high as its own proportions make it, instead of a 30 by 44 box that cut it. A longer cover stands higher over the strip, with the strip's rim rising around it; the strip itself keeps its height. Phones and tablets are unchanged.
- **Statistics, Settings, Conversations and the Trash have one width on a computer.** They were 1120, 1056 and 780 pixels wide, and the Trash took the whole window. All four now share the width of the statistics, with the same edges, so moving between them no longer shifts the page; a section of Settings goes out to that edge. The library and the covers still take the whole window. Phones are unchanged.
- **The books abandoned take less room in the statistics.** The row of their covers under Reading now is gone: they are counted in the figures at the top, and on the year's shelf they stay as striped spines in the month they were left, with their number under the books read.
- **The library's covers have the soft shadow of the statistics' covers.** In the grid each cover now sits on the same light shadow as the books in Reading now; the series' piles keep their own.
- **A device disconnected in Settings › Devices is told so.** Its next request is answered `device_revoked`, and only that answer lets Foliore for Kindle erase its copy of the library; any other refused sign-in keeps the books on the device until the same account signs in again. See docs/devices.md.
- **Improve and Redo are one button, for one book and for a series.** The Improve button under the current cover and its window are gone: "Redo the current one" (and "Redo the current ones" for a series) does both. With no style, no covers to follow and nothing in the request, it improves each cover as it is: the same art, words and colours, sharper and cleaner, in the cover's own proportions. With a style, covers to follow or a request that asks for another look ("more painterly"), it redraws the covers in that style as before. A request for a small change ("take off the price sticker", "no blurbs") keeps the cover's look and changes only that; the AI reads the request to tell which it is. The arrow beside the button chooses the resolution, as Improve did: the cover's own, 1.5× or 2×, each with its size in pixels for one book (on a phone in a sheet). Covers only improved are kept in the history as improved, are not checked by the AI, and the conversation says "I improved the current cover".

### Fixed

- **Reading time sent again by a device counts once.** When Foliore for Kindle loses the server's reply and sends the same reading report again, with the same report ID, it gets the first answer back instead of adding its minutes a second time. Devices that send no report ID work as before.
- **The statistics no longer read "Read in undefined".** In a library whose books read all have no date (read elsewhere, and marked read without one), the year's shelf showed "Read in undefined" with 0 books. It now shows only once a book has a date it was read or left.
- **The installation check no longer lists the dictionaries as not Foliore's.** Settings › Updates › Installation showed data/dictionaries/ as something to look at, "Foliore does not keep this in the data folder", and offered to quarantine it. The folder of the dictionaries, and the note the server leaves when a background process fails, are now known as Foliore's own, and a new installation accepts a data folder that already holds them.
- **The figures at the top of the statistics leave no gap on a phone.** Seven figures (with the books abandoned and the hours of reading) made a row of four and a row of three, with an empty place at its end, and on a small phone a last figure alone on its row. The figures are now in rows of three, and the hours of reading, alone on the last row, take the whole row, centred, their number and their words side by side; five figures make a row of three and a row of two that fills the width.
- **A change asked in the conversation for a set redrawn from the current covers reached its covers.** It was dropped before, and the covers came out as the set before it.

## [0.29.0] - 2026-12-05

### Added

- **Dictionaries can be kept in the browser for offline use.** They still live on the server, and Settings › Dictionaries now says so under each language: "Only on the server", with "Keep for offline use", or, once saved, "Available offline", with "Remove". Keeping a language downloads its dictionaries into this browser with their progress (Cancel stops it), and anyone can do it, not only administrators. The reader then finds words in that copy, in a few milliseconds, whenever it holds the book's language, and with no connection at all; otherwise it asks the server as before. The copy follows the server's updates and removals, and signing out deletes it.
- **Covers can be redrawn from the ones the books already have.** In Edit › Covers, "Redo the current ones" (at the foot, beside Generate and Use cover) draws each book's own cover again with the style tags and the request: the same composition, imagery and words, in the new style, without blurbs, quotes or award lines unless they are asked for. Nothing is researched, themed or planned, so it starts at once. In a series the first cover redrawn guides the style of the others, and Visual unity, Volumes and Sets apply as for new covers. With one book the button is "Redo the current one". In the conversation, asking to rework the existing covers ("from the originals") does the same, and a set or version redrawn from them says so.

### Changed

- **The covers to keep the look of are in the Style panel, and include the author's other books.** The row of library covers moved from its own line into the panel the palette button opens, under the style tags, as "In the style of these covers"; the palette's count adds the covers chosen. It lists the other books of the series first, then the author's other books, so it is no longer empty when the whole series is being edited. The AI is told which covers are of the series and which are only by the same author.
- **The Covers screen asks on one line.** The request is a single line as high as the buttons, beside the palette, and the buttons that draw (Redo the current ones, Generate) moved to the foot beside Use cover; on a phone they are their icons.

## [0.28.0] - 2026-12-05

### Added

- **Reading devices, for Foliore for Kindle.** Settings has a new Devices section: Connect a device shows the server's address and a six-digit code, good once for ten minutes, to type on the device, and the page shows the device as soon as it is in. Each device is listed with when it was last used and a button to disconnect it. A device can also sign in with the user name and password, typed once: it keeps neither, only a token of its own, which lasts until it is disconnected and stays when other browsers are signed out. With it a device keeps a copy of the whole library and reads it offline: the list it syncs with, each book's prepared EPUB (downloaded again only when its text or cover changes), the covers, and the reading, ratings and statistics in step with the web. It talks with the AI about the library and about the book it reads, when the account has a key, and applies nothing the AI proposes. It changes no book and no setting. See docs/devices.md.
- **Dictionaries in the reader, in every language Wiktionary has.** On a computer, a double click on a word opens a card under it with its definitions: one tab per language of the definitions, the words linked in them open in the card (with a way back), and ✦ asks the AI about the word when the account has a key. On a phone or a tablet, a touch held on a word marks it with two handles and opens a sheet from the bottom, which grows when pulled up and goes away when pulled down; pulling the handles over a passage turns the sheet into Copy and Ask the AI. The reader marks the text itself there, so the browser's own selection menu and assistant bar no longer come up over the book. Words are found through their other forms (plurals, conjugations), in the book's language first. In Settings › Dictionaries, administrators choose the languages of the definitions and add the languages of the words; each dictionary is downloaded once, checked, and serves every account, and Foliore for Kindle takes the same files. When a book's language has none yet, an administrator can download it from the card. The dictionaries are Wiktionary's (CC BY-SA 4.0), built by xxyzz/wiktionary_stardict and repacked on this repository's dictionaries release. See docs/dictionaries.md.

### Changed

- **With the mouse, a click in the middle of the page shows or hides the reader's bars a moment later**, after making sure it is not the first click of a double click on a word.
- **The reader has the whole screen in the installed app on Android.** On a phone or tablet, from the first touch in the reader until it is left, the status bar and the navigation bar are hidden, whether the reader's own bars are showing or not. The browser shows its short notice on how to leave the full screen once, as it starts. Android's Back ends it (and brings the reader's bars back if they were away), and so does leaving the app; the next touch starts it again. A browser tab, a computer, iPhone and iPad keep things as they were.
- **Editing several books says plainly what the shared fields do.** The section is now "Edit all at once", and its empty fields say "Change in all" instead of "Each book keeps its own", which read like a value. Where that does not fit on one line, as on most phones, they say "For all". The language field no longer keeps room for a dropdown arrow there, so its hint fits like the others'.
- **The header's search, account and Read are glass too.** On a computer and an upright tablet the search field, the account's pill and a book's Read (or Save) were solid, light or dark, over the header's glass. They are now the same glass, only more opaque: what scrolls behind shows through them half as much as through the header, so the text stays as easy to read over bright covers, in the light theme, the dark one and its darker background.

## [0.27.0] - 2026-12-05

### Added

- **Books started and left can be marked Abandoned.** The mark after a book's title on the library now goes round three ways with the mouse: unread, read, abandoned (a dash in a hollow circle, in terracotta), and unread again; the choosing's mark does the same for the books chosen. On the book's page, the Read window offers "Mark as abandoned", and an abandoned book's offers read or unread. An abandoned book keeps the place it was left at but leaves Reading and Continue reading, and Organize › Reading gets "Abandoned". Reading on from a new place takes the mark off, and reaching the end marks it read. Marking a read book abandoned brings back how far it had got before it was marked read.
- **The statistics count the books abandoned.** Their number joins the figures at the top, a row of them shows how far each got and the month it was left, and on the year's shelf they lie striped on the month they were left, outside the books read and their count.
- **The MCP connector knows what was read.** list_books and get_book tell each book's reading (unread, reading, read or abandoned, how far and when), list_books finds books by it, and the new set_reading marks books read, abandoned or unread. The conversation about the library knows which books were abandoned, and how far.

### Fixed

- **Clicking another star changes the rating instead of taking it away.** On a computer the stars under the mouse already show the rating they point at, so a click seemed to do nothing, and a double click, or a click repeated while the page was busy, gave the new rating and took it away at once. The second click of a double click with a mouse no longer undoes the first, and the stars answer a click at once: the star given pops, and a rating taken away goes dark without waiting for the mouse to leave. Only a click of its own on the rating's star takes it away, on a book's page and on the library's covers; a finger can still tap a star twice to give the rating and take it away.
- **Claude shows Foliore's own icon beside the connector.** Claude takes a connector's icon only when it is written into the connector's answer, never from an address, so a Foliore on a subdomain (books.example.com) showed the main site's icon (example.com's) instead. The connector now sends its logo inline too, as a small picture, before the addresses other clients use. Claude keeps the icon it got when the connector was added: remove the connector in Claude and add it again to see Foliore's.

## [0.26.0] - 2026-12-05

### Changed

- **Another cover can be asked for while the AI works, and it waits in line.** While the AI is still looking the book up, planning or drawing, the style, the proportion, the versions and the request stay free, and the button reads "Add to queue" instead of being blocked. The cover asked for joins the same conversation, uses the same research (the book is not looked up again) and starts as soon as the first one is being drawn; its empty frame shows the styles it waits with, and its theme is not one already drawn. A cover that is ready can be used while the others are still drawn. A series' sets wait in line the same way, each book looked up once.

### Fixed

- **A list flung into its end goes on into the stretch.** Since 0.25.0, on a phone and a tablet, a list scrolled fast stopped at its end for a moment before it stretched, and only a little: the stretch now starts as the list gets there, at the speed it came with, and slows down into it before it goes back.
- **Choosing books no longer makes the library flash, and a click chooses a book once.** On a computer, choosing the first book or unchoosing the last made every book of the library over again: all the covers went blank for a moment and came back one by one, and with many books the page stopped long enough for the next click to land on it, so a book could be chosen and unchosen at once. The books now stay as they are and only change how they work, and the second click of a double click with a mouse no longer undoes the first (a finger can still tap a book twice to choose it and unchoose it).
- **New conversation works again in Edit.** In Edit › Covers, the button next to the conversation's X stayed greyed out once covers had been made, for one book and for a series. It starts a new conversation again, which looks the book up and plans anew, while the one before stays in Conversations to go back to.

## [0.25.0] - 2026-12-05

### Changed

- **Back closes the search and the choosing of books first.** On a phone and a tablet, either way up, Back on the library with a search open or books chosen now closes the search, or stops the choosing (the one opened last goes first), and stays on the library, instead of leaving it or, in the installed app, closing the app. A search kept while a book is open closes the same way once Back has brought the library back. A computer is unchanged: Esc does it there.
- **Sheets go down as they rose.** On a phone, a sheet closed by a tap outside, Back, Esc or one of its own buttons (Cancel, Save) no longer vanishes at once: it goes down in the same 260 ms it took to rise, its motion played backwards, while the shade behind it fades. The account's menu, the ✦'s list and the conversation about the library close the same way, in the same time. Pulled down by its handle, a sheet finishes its slide before it closes, its shade fading with it. With "reduce motion" on, sheets still close at once.
- **About › Integrations lists Anthropic.** Its key, added in 0.19.0, now has its line next to OpenAI and Kindle, with its website and terms, and the terms of use name its API among the optional services.

### Fixed

- **The header's titles keep their tails.** On a phone, the bottom of the g in "Configurações" (and of a ç, j, p, q or y in any title of the header) was cut off; the titles are whole now, on a computer too, and a title too long for its line still ends in "…".
- **The books stretch at the ends again, and a pull down at the top reloads the page.** Since 0.14.0 the header and the bottom bar stay put at the ends of a page on a phone and a tablet, but the books lost their stretch with them, and the browser's pull to refresh went too. Now what is between the bars stretches by itself: pulled past the top or the end of a page it stretches and goes back when let go, and flung into an end it stretches for a moment, more the faster it went, while the header and the bottom bar stay where they are. Pulled down where the page already is at its top, a circle comes down from under the header and, let go once its arrow is whole, the page reloads, as in Chrome; let go before, nothing happens. The page does it by itself, the same way in every browser, in a tab and in the installed app; windows and sheets over the page keep theirs, and with less motion asked for in the system nothing stretches (the reload stays).

## [0.24.0] - 2026-12-04

### Changed

- **An upright tablet opens what is at the top as a computer does.** On a tablet held upright, 840 px wide or more, what its header opens now opens under it, as on a computer and a tablet turned sideways, instead of some things rising from the bottom: the ✦'s list and Organize are small windows under their buttons, the library's search is a field always open in the header (its button is gone), and the conversation about the library is a column at the right, over the bottom bar and clear of the book standing in its middle. A tap outside only closes the small windows, without opening the book under it, and Back closes them too. The bottom bar, the account's menu over it and the book's page stay as they were; a phone is unchanged.
- **The privacy notice tells everything that leaves the server.** About › Privacy now covers the Anthropic key, the passage from the middle of a book sent when the details are filled in, what the conversation about the library sends (a line per book), the reader's conversation and voice (the microphone, and the voice going straight between the browser and OpenAI), the reference images kept for a few hours, the AI's conversations kept encrypted, the ratings, reading dates and reading time, the updates' checks on GitHub and the MCP connector.
- **Back in the installed app retraces the way to the library, then closes the app.** Going back to the library (from Library, Foliore, Esc or a book's Back) no longer adds it to the history again: it goes back to the library the app opened on, so Back there closes the app instead of going through every book opened before. A book's Back to the statistics or to its series, and the reader's Back to the book, go back a step the same way; the reader's Back to a book it was not opened from takes the reader's place. An app opened on a book gets the library behind it. The windows and sheets that Back closes are as before, and so is a browser's tab. It needs a browser with the Navigation API (recent Chrome, Edge, Safari and Firefox); older ones keep the browser's history as before.

### Fixed

- **No word is hyphenated or cut in the field names.** On the book's page and in Edit, the column of the names is at least as wide as their longest word in the language and the device's font, so German's "Erscheinungsdatum" or Italian's "pubblicazione" stand whole on a phone as on a computer.
- **The conversation about the library looks right again.** Since 0.23.0 its styles were lost: on a computer the message box sat half under the footer, and on a phone the sheet had no shade behind it, no handle at the top and its box out of sight under the bottom bar. The asset check now fails on a stylesheet whose comments, strings or braces are not closed.

## [0.23.1] - 2026-12-04

### Removed

- **The reader no longer opens a book's images.** A tap on an image is a tap on the page, as on the text (it shows or hides the bars, or turns the page at the sides): on a phone the image's sheet opened too often by mistake.

### Fixed

- **Edit's tabs stay whole on a phone.** Data, Covers and Conversation, and the AI's tabs in its other windows, stop just under the sheet's handle as the sheet scrolls, instead of half behind it.

## [0.23.0] - 2026-12-04

### Added

- **Mark a book read or unread from the library, under the mouse.** On a computer, a hollow ✓ shows after the title of a book not read while the mouse is on the book, and a click on it marks the book read; a click on a read book's green ✓ marks it unread (its progress and place go, as on its page). The book stays in view until the reading filter changes.
- **A conversation with the AI about the whole library.** The ✦ (shown with an AI key) opens **Talk about your library** first: ask about the books, your reading and your taste, or ask for changes to many books at once, such as checking every publication year. On a computer it opens as a column beside the library; on a phone as a sheet that its handle drags closed, with the library behind it still. The AI sees one short line per book (title, authors, series, year, publisher, language, tags, rating and reading), never the books' text, and reads a book's whole details only when it needs them. The books it means show as covers under its answer; the changes it proposes are listed by book, from what each field is to what it would be, and nothing is saved until **Apply**, which **Undo** takes back (a field changed again since is left as it is). It uses the provider, model and effort chosen for metadata, and its conversations are listed in Conversations with the others.
- **Covers in four proportions.** Edit › Covers asks for the **Ratio** next to how many versions or sets: 5:8 (the usual ebook), 2:3 (a printed book, the default), 3:4 (an e-reader's screen) or 1:1, each with an icon in its real shape. GPT Image 2 and later draw any of them at about the pixels of the standard portrait; the older image models draw only 2:3 and 1:1, so 5:8 and 3:4 can't be chosen with them (a tip says why). Every cover of a series' set has the set's ratio, also one drawn again; the covers show in the shape they were drawn. The MCP connector's **generate_covers** takes it too, as `aspect_ratio`.

### Changed

- **Edit's Covers tab, redone.** The choices come first, two to a line: **Versions** and **Ratio** for one book; **Sets** and **Ratio**, then **Visual unity** and **Volumes** (no number or numbered) for several, its explanation in a tip on a computer and under it on a phone. Then the request on one line, as in Data: the palette that opens the styles under it (with how many are chosen), the request with its images, and **Generate**. The covers follow in one row, the book's own first with **Replace**, **History** and **Improve** under it, then the versions drawn, each in its shape and with a short caption. **Find covers** sits in the buttons' line, as **Search metadata** does in Data; finding and improving open in a window of their own, with their own **Use cover**. With several books, the books' current covers come before the sets, each with Replace and History.
- **Covers without an AI key.** Edit › Covers shows the book's current cover beside its last covers in the history, to choose one and **Use cover**, with **Upload image** and **Cover history** in the buttons' line; with several books, the current covers with Replace and History.
- **Tips wait a moment.** Every tip in the app (the icon buttons, the styles' names, the statistics' charts) shows after half a second under the mouse or the keyboard's focus, and moving to the next one while one is open changes it at once; on a touch screen a finger held on a button shows its tip without pressing it. The icon-only buttons of the covers, the conversation and the images have one.
- **A chosen style changes only its colour,** no longer growing a ✓, so the names around it stay where they were.
- **Fill in with AI is one line in Edit.** At the top of Data, without the card around them: the library books whose style the AI keeps, small on one line (**Fill in the style of these books** and as many covers as the line has room for, the series' books first), then the notes and the **Fill in with AI** button side by side, the field as high as the button and growing as you write. On a phone the notes and the button take a line each, the whole width, and the field shows only its name.
- **The years of publication on a phone run down the screen.** On a phone and an upright tablet the chart has a row for a year or a few, with dots a finger can see. A touch shows the nearest book in a card of covers; a finger held on the chart, or moved sideways along it, runs through the books, and once it lets go the covers slide through all of them in the order they came out. The middle cover opens the book, and on the way back the card is open on it again; Back, Esc or a touch away closes it. On a computer the chart stays across, with its tips.
- **The statistics keep their place.** A book or a series opened from the statistics goes back there (Back, Esc, the browser's or the phone's back), and the page is where it was left, with the same year on the shelf and the series as they were shown. Opened from the menu, the statistics start at their top.
- **Settings on a phone is a list with a page for each section.** The account comes first, then a row for each section with its icon and name (the Trash with how many books are in it, Updates with its dot for a new version); a row opens the section as a page of its own, with its name and Back at the top, and Back goes back to the list. The Trash's row opens the Trash itself. On a computer, a tablet turned sideways or a big tablet, the list beside the sections now shows from 840 px, and each section has its own address (#/settings/kindle, #/settings/updates…), so a reload keeps it.
- **On a phone every window rises from the bottom, as Conversations does.** Organize, Edit, Share, the book's details, the reader's options, the confirmations and every other dialog are sheets the width of the screen, round at the top, with the handle and the colour of Conversations and the account's menu (a step lighter than the page in the dark themes): pulled down, a tap outside, Back or their own buttons close them (Edit still asks about changes not saved, and comes back up). The X is gone from their headers. Organize has no title and lets the library show through as the choices change it. Tall ones (Edit, the reader's options) reach up to just under the status bar and scroll inside.
- **Choosing books ends when the last one is unchosen.** The selection's bars (its header on a computer, the bottom bar on a phone) are there only while at least one book is chosen; unchoosing the last one, or clearing the selection with its button, goes back to the library as Esc does.

### Fixed

- **A read book's ✓ comes right after the "…" of a title cut at two lines,** instead of at the far end of the line.
- **The sheets that rise from the bottom on a phone can be pulled down to close.** Conversations (the ✦) and the account's menu go away when pulled down by their handle, with a finger or the mouse, or by a pull down anywhere in them; a short pull puts them back. While one is up, the library behind it no longer scrolls under the finger.

## [0.22.0] - 2026-12-04

### Added

- **Search metadata on several books at once.** Edit on several books has **Search metadata** too (first in Data without an AI key, in the buttons' line with one): each book is searched in the open catalogues, two at a time, with its best result ready, another result to choose and the fields it changes on request. The fields ticked at the top, the same for every book, go into the fields of the books ticked; a ticked cover replaces the book's cover right away, as with one book.

### Changed

- **Library and Foliore bring the library home.** On the library, **Library** (in the header on a computer, the bottom bar on a phone) and the **Foliore** logo clear the search and go back to the top of the whole library; on a phone and an upright tablet, a tap on the title **Foliore** goes to the top too. From another screen they go back to the library as it was left, search included, and a second tap clears it.
- **The AI's ✦ is in the header on a phone and an upright tablet,** before the screen's actions (on a book's page, where the title's balance was), with its progress ring and the dot for something new; it opens Conversations in a sheet that Back, Esc or a tap outside closes. The small bar over the bottom bar is gone.
- **The AI's year is the year a book was first published,** in its original language, never this edition's, a reprint's or a translation's (Dom Casmurro is 1899): on one book, on several, in their conversation and in the MCP connector's metadata standard.

### Fixed

- **A series' stack, closed, stays inside the gap between books.** Its covers behind showed more the larger the covers, so stacks side by side ran into each other; they now show the same few pixels at any size, and open out under the mouse as before.

## [0.21.0] - 2026-12-04

### Added

- **The day a book was read, on its page.** Read (✓) on a book already read opens the day its reading ended, to give or take away (**No date**), and **Mark as unread**; on a book not read, one tap still marks it read. The day shows under Read on a phone or a tablet, on the stars' line, and on a computer under the stars (**Read on …**, or **Read**), which opens it too. Statistics count the book on that day.

### Changed

- **The AI shows only with an API key.** Without an OpenAI or Anthropic key in Settings › AI, the ✦ in the header and the account menu's Conversations are gone too (Edit, the reader and a book's page already hid the AI), and the page no longer asks the server for conversations. A key saved or removed there shows or hides them at once.
- **Without an AI key, Edit on one book opens with Search metadata at the top of Data,** where Fill in with AI would be, instead of in the buttons' line.
- **Statistics › Year of publication piles the books by year,** one pile for each year, its dots as large as the years shown leave room for; the axis is still marked by decade.

### Fixed

- **Books marked read are no longer counted in Statistics as read the day they were marked.** A book read to its end in the reader is read that day, and so is one being read here in the last 30 days and then marked read; any other book marked read (read elsewhere or long ago) counts among the books read, at no known date, outside the year's piles, the calendar and the streaks. The books already marked read are sorted the same way by the update.

## [0.20.0] - 2026-12-04

### Added

- **Ratings, 1 to 5 stars.** A book's page has five stars under its author: a tap gives the book that many, a tap on the same star takes them away (and on a computer the keys 1 to 5, or 0). **Organize › Show › Rating**, off by default, puts a star and the number at the end of the author's line in the library and, under a mouse, five stars on a cover's foot that give the rating without opening the book. **Organize › Sort** has **Highest rated** and **Lowest rated**. The rating belongs to the book: it stays through a new file and the Trash, and the MCP connector's `get_book` shows it.
- **Statistics.** A page of the library in numbers, first in the account menu on a computer and a phone: books, read, being read, authors, series and hours of reading; the books being read; the books read in a year as piles of spines in their covers' colours, month by month, with the busiest month and how long a book takes; the reading rhythm, with the current and longest streaks of days, the last 7 days, the year, a calendar of 53 weeks and the hours and days of the week read most; ratings, with the average, how many books have each and the five-star covers; authors and series, how much of each is read; languages, genres and years of publication. Pointing at anything tells more about it.
- **The reader counts the time read,** while its page is shown and was used in the last five minutes, and sends it with the place read, offline too. The server keeps it by hour (an update brings the new table). Days before the time was counted show in the calendar from when books were last opened and read to their end.

### Changed

- **"Updated" closes by itself 10 minutes later** in Settings › Updates, as does the result of a going back or a fix that went well: coming back to it after that (from another section, tab or window) finds it gone, while it stays as long as it is being read. It still doesn't show on the next visit once it has been seen, and a failure stays until it is closed. The copy taken before the update stays under Backups.

### Fixed

- **Closing Edit while the AI fills in the details only puts it away.** It asked to save or discard what the AI had brought, even before it was done; now the work goes on in Conversations, and Edit, opened again from there or on the same books, has what the AI brought in its fields. Closing asks only about what was changed by hand.
- **Edit's title and the conversation's are centred on the conversation's buttons,** on one baseline, instead of standing below them.
- **Fill in with AI's box is closed at the bottom again.** Its button stood over the box's lower border, which showed only at the corners.
- **Edit's buttons stand under a line, with as much room above them as below.** On a phone, and in any dialog whose content scrolls without a conversation beside it, the buttons at the foot no longer touch the dialog's lower edge.
- **A series' stack opens out over the books on both sides** under the mouse, and stays over them until it has closed. The book to its right covered it.

## [0.19.1] - 2026-12-04

### Changed

- **Trash moves down in Settings,** between Updates and About.
- **AI covers of one book draw one version unless asked for more,** and **Style** opens folded until tags or notes are given.
- **Edit is tidier.** The library's books chosen for the AI to fill in details, and for a series' covers, say what they are for: the AI follows them. **Change by hand on every book** names the fields set on all the books at once. What the AI sends with the API key is behind an "i" beside the dialog's buttons, on Data and on Covers. On a series' covers, what the chosen visual unity means stands beside its buttons and **Number the volumes** beside the sets, and **Generate** and **Use covers** sit at the dialog's foot as **Save** does on Data. The dialog's title and the conversation's are on one line, at the same size.

### Fixed

- **Continue reading in a computer's footer rises around its cover in Firefox too.** There the strip's glass stood at full width above the footer, as high as the cover, instead of only around it as on the phone's bar.

## [0.19.0] - 2026-12-04

### Added

- **Claude can write for the AI,** with an Anthropic API key beside the OpenAI one in **Settings › AI**. With both keys, **Provider** (OpenAI or Claude) is chosen for the covers and for the details, each with its own model; Claude's newest is the newest Opus the key lists. Claude fills in the details, researches the book on the web and writes each cover's prompt; the covers themselves are always drawn by OpenAI, and the conversation in the reader and the voice stay on OpenAI. With only Anthropic's key, the details and their conversation work, and Edit's Covers screen has no AI covers.
- **Edit: a book's details and covers in one dialog, with one conversation.** Edit, on one book or several, from the library or from a book's page, has two screens. **Data** has every field of each book, typed by hand or filled in by the AI in the same fields: what the AI set is marked ✦ until it is changed by hand, and with several books the fields to set on all of them at once are there too. **Covers** has each book's cover, to change by hand or see its history, and the covers the AI finds, draws or improves (**Find**, **Generate** and **Improve** on one book, sets on a series). With an AI key, one conversation runs beside both screens (a tab on a phone), and a message goes to the screen in sight. On one book, **Search metadata** looks in the open catalogues, as on its page before.
- **Each book is researched on the web once.** The research the AI does to fill in a book's details is the one its covers are drawn from, and the other way round, in the same conversation and in the next ones.
- **MCP connector.** Claude, or another assistant with MCP, can now work on the library at `index.php?mcp`: find books, read and change their details and covers, and ask Foliore’s AI to fill in a book’s details (`fill_details`), draw covers (`generate_covers`) or find the published ones (`find_covers`), the same way the app does. Each account makes its own token in **Settings → MCP connector**, shown once as the connector’s address and as the command for Claude Code, and can make a new one or revoke it. The connector shows Foliore’s icon. A call that waits for the AI keeps its connection busy and answers before the web server’s time limit; the work goes on on the server, and `check_request` brings it. Covers drawn this way stay in the book’s conversation and cover history. See [docs/mcp.md](docs/mcp.md).
- **Series in stacks,** a choice in **Organize**, under Series, off by default. The books of a series that the library shows become one stack, with the series' name (and its ✓ once every book is read), the author and how many books. A series with a single book shown stays a book, and a search shows the books themselves. A stack opens the series' own screen, its books in their order, where a book's **Back** returns to; choosing a stack chooses all its books.
- **Start a conversation about covers over.** The new-conversation button beside the conversation's close button (beside the dialog's own on a phone), in a book's AI covers and in a series' covers from Edit, goes back to empty options: the next covers start from a new research of the book, or of every book of the series, new themes and new sets. The conversation before stays on the Conversations page, with its covers and sets.

### Changed

- **Continue reading is in the footer on a computer.** The book being read sits at the left of the thin strip at the bottom, its cover standing up out of the strip as on the phone's bar, with **Continue reading** and how far it was read along the strip. It takes the place of the shelf at the top of the library, and is not on a book's page, which has its own **Read**.
- **Edit, Kindle and Share end the selection.** Once one of them is used on the books chosen in the library, the books are no longer selected. **Read** and **Not read** still keep them chosen, so they can be marked back. Books Kindle could not send are listed in its report instead of staying selected.
- **AI covers open with the style tags, the notes and the library's covers unchosen** each time, and again after starting over; the number of versions or sets, the visual unity and the volume numbering stay as chosen.
- **A book's page shows its details, and Edit changes them.** **Edit** beside the metadata, and the pencil beside **About this book**, open the Edit dialog on the book, which saves them; the page has no **Save** of its own any more. Its conversations open on the book's page. With one book chosen the library says **Edit** instead of **Edit together**.
- **The AI's About is longer:** two paragraphs, three at most when the book has that much to say, instead of a single short one.

### Fixed

- **Pictures in a book take on the reading theme again,** in pages mode too, where the page turns showed them as white boxes on the paper page and black boxes on the dark one. On **Paper**, every picture but the cover is printed on the page, so a white background disappears, colours and photographs included. On **Dark**, drawings in one ink (line art, engravings, ornaments, decorated initials, in black or in one colour) turn light on the dark page and keep their hue, while photographs and coloured pictures keep their colours. Scans on cream or grey paper and dense decorated initials are now recognised too, and on **Light** their paper becomes white. **Adapt illustrations to theme** in the reading options still turns it all off.
- **A series shows as a pile of its books' covers in Conversations,** from its newest set, the first book on top. With one set, the list showed a single cover; with several, the first book's versions. Conversations listed before are updated once, keeping their place.

## [0.18.0] - 2026-12-04

### Added

- **What drew each cover of a series' set.** Under each set, **Prompt** opens the style tags, the visual unity and your notes it was drawn with, then each cover, which opens the prompt the image model got for it, word for word, with the images sent along (the set's first cover, covers from your library, your reference images) and a button to copy it. It is kept with the conversation and loaded only when opened.
- **Number the volumes on the covers,** a choice for a series' AI covers, off by default. Unticked, the covers carry no volume number or numeral, and the AI is told so when it plans, draws, checks and redraws them in the conversation.

### Changed

- **AI covers no longer lean towards a vintage, paper-textured look.** The art director's instructions, themes and plans take the look, medium and finish from each book and the style tags chosen, with no default of aged paper, grain or patina unless asked for. When several style tags are chosen, the AI fuses all of them, giving each a clear role, instead of dropping some.

### Fixed

- **Every cover of a series' set is the same size again.** A cover with a short title, or one whose picture was still loading, could show smaller than the others in its set.

## [0.17.1] - 2026-12-03

### Changed

- **The AI's conversations keep what was applied from them.** Back in a conversation whose cover was used, the cover shows as applied and **Use cover** reads **Cover applied** until another version is chosen; a series' covers used show as applied and are not ticked again; a preview saved with the book reads **Preview applied**; and books of a batch whose previews were saved show as applied and are left out of **Apply**. Something new from the AI (a new preview, a book changed in the conversation, a cover drawn again) can be applied as before.
- **Closing the AI's fill-in or series covers closes Edit too.** Opened from Edit on the chosen books, they used to bring Edit back when closed; now you land on the library, with the books still chosen.
- **Series covers start with one set,** instead of two. More can still be chosen before drawing.

### Fixed

- A conversation with the AI opened again on a phone no longer shows an unread answer on its Conversation tab.

## [0.17.0] - 2026-12-03

### Added

- **The library filters by reading:** All, Unread, Reading or Read, next to the series filter.
- **Visual unity for a series' AI covers:** **Same collection**, where the covers share their type, technique and finish while each book has its own palette, composition and idea, or **Same layout**, where every cover keeps one grid and the same places for its words, with the motif and an accent colour changing from book to book. Same collection comes chosen.
- **What each style tag for AI covers does**, under the mouse on a computer, and under the tags on a phone or tablet for the last one chosen.

### Changed

- **The library's filters and look open in a small window under their button,** like the AI's list, instead of a dialog over the page. Choices apply as they are made; a click outside, Esc or Back closes it.
- **Marking books read or unread while choosing books keeps them chosen,** so they can be marked back at once. Books marked while a reading filter is on stay in view until the choosing ends.
- **On a computer, the library's search is always open in the middle of the header,** a field shaped as the account's pill (in a narrower window it stands just before Library); on the right come Library, Import, organizing, the AI's work and the account. "/" goes to it and Esc empties it.
- **On a phone, the library's search takes the header's place, as choosing books does:** a button to close it and the field where the title was, coming in with the same short motion. The books no longer move down when it opens.
- The ✦ of the AI's work is as far from the header's other icons as they are from each other, and has no round background under the mouse.
- **On a computer, a book's Read (or Save, with changes not saved yet) stands in the middle of the header,** a pill in the accent where the library's search is; on the right come Library, Read or not, Kindle, Share, Export, the AI's work and the account.
- **The titles under the covers in the library are a little larger** (16 px instead of 15).
- **AI covers are designed around one sharp idea from the book,** with the type composed with the image, and no longer fall back on the title at the top, one object in the middle and the author at the bottom. For a series, the plan gives every book its own palette and composition, so the covers are no longer one cover with a small detail swapped.
- **More style tags for AI covers: 48 now,** adding contemporary editorial, clothbound, letterpress, Baroque, illuminated manuscript, Impressionist, Expressionist, gouache, charcoal, screenprint, folk art and stained glass.

## [0.16.1] - 2026-12-03

### Changed

- **Faster to open and to use.** The page loads a screen's code only when it is first shown (Settings, Trash, Covers, Conversations, the reader, the Kindle converter), the library and the covers ask the server for less, covers and photos are checked instead of downloaded again, scripts and styles stay in the browser between updates, and the database has indexes for what it looks up most.
- **On a computer, the round marker that chooses a book is a little smaller** (24 px instead of 28), and a cover no longer darkens under the mouse. On phones and tablets the marker keeps its size.

### Fixed

- Starting the first account's library over (a forgotten password without the recovery key) no longer deletes the other accounts' photos, shared links and AI work in progress.
- A request larger than the server takes is answered as too large instead of being read as empty.
- The same upload finished twice at once is imported only once, and an import that fails keeps the uploaded file, so it can be tried again.
- "Edit in batch" leaves out books in the Trash and numbers a series without gaps.
- When a voice conversation in the reader ends, its last words stay, and long answers in books in non-Latin scripts no longer fail.
- In the reader, search marks every match in a paragraph, not only the first, and a sideways swipe on a trackpad turns the pages of right-to-left books the right way.
- After a long press on a book on a phone, the next tap is no longer lost.

## [0.16.0] - 2026-12-02

### Added

- **Continue reading on a computer.** The top of the library shows the book you are reading now, with its cover, how far you read and **Continue**, which opens it where you left it, as the phone's bottom bar does. Reading more than one, the last two stand side by side. It lines up with the covers below, and a book read to its end leaves it.
- **Books marked read.** A book read to its end is marked read on its own, and any book can be marked read or not read by hand: on its page (the ✓ in the header on a computer, **Read** beside the title on a phone or tablet) or for many at once from the selection (**Read**, or **Not read** when every book chosen is read already). In the library a read book has a ✓ in a full circle right after its title, and no progress bar under its cover; opened again, it shows its progress until it reaches the end. **Not read** clears the book's progress and its place, so it opens from the start; its bookmarks stay.
- **The AI keeps working with its dialog closed.** The covers of a book or of a series, the details of a book and "Fill in with AI" in a batch are now done on the server: close the dialog, go to another book, close the browser, and the work goes on; open the dialog again and it shows where the work is, or what it finished. Each conversation is kept on the server, sealed like the library, and the same dialog on another computer or phone takes it up. Where the server can't start work of its own, the page starts it, and it goes on until it ends even if the page is closed then.
- **✦ for the AI's work**, beside the account in the header on a computer: a ring shows how far the AI is while it works, and a dot that something came you haven't seen. It opens a list of what the AI is doing and did last, with ■ to stop one, and a tap opens a conversation again where it was had: a book's covers or details on its page, a series or a batch in the library, the reader's in the reader. On a phone or a tablet held upright, a small bar over the bottom bar shows the same while the AI works or has something new, with how many more there are; a tap opens it, or the list when there are several, and × puts away what was new.
- **Conversations**, in the account's menu: every conversation with the AI, newest first and by day, with the covers it drew, what it is doing now or the last thing said, and a dot on the ones with something new. Show only covers, details or the reader's, open one again where it was had, or delete one (its covers stay in All covers); on a phone, rest a finger on a conversation to delete it.
- **The reader's conversation goes on next time.** It is kept on the server and comes back when the book is opened again, also on another device; a button beside "Up to where I am" starts a new one, and the one before stays in Conversations.
- **Stop the AI, or steer it while it works.** While the AI researches, plans, draws or answers in a conversation beside covers or details, the send button becomes a stop button. Stopping leaves what it already finished (a cover being drawn is still shown when it comes, since it is paid for) and starts nothing more; a cover that was waiting is marked as not drawn. A message sent while it works stops it the same way, and the AI answers the message instead.
- **Keyboard shortcuts on a computer.** On a book’s page, ← and → go to the book before or after it in the library’s order (its sort, filters and search), sliding the page the same way; Esc goes back to the library, with that book in view and under the keyboard; Enter opens the reader; Ctrl+S (⌘S) saves the changes. A book with unsaved changes asks first, as for a click. In the library the arrow keys move between the covers as they stand on the screen, with Home and End to the first and the last, and Esc also closes the search. In the reader Space and Shift+Space turn the page as the arrows do, F hides the bars or shows them again, / searches the book, and Esc steps back one thing at a time: the bars, the passage selected, the conversation, then the book’s page. Esc also goes back from the Trash and the covers, and **?** lists the shortcuts on any screen. No shortcut acts while you type in a box, and Esc closes a dialog first.

### Changed

- **Start reading in one browser and go on in another**, a phone and a computer or any two signed in to the same account. The book already opened at the latest place read anywhere; now a library left open in a tab or an installed app shows the book you read elsewhere, and its progress, when you come back to it, and a reader left open moves to where you read further in the other browser, with an Undo for a few seconds. The place this browser keeps is only used when it was read offline and has not reached the server yet, so a device's clock no longer decides which place wins.
- **The AI chooses the covers' themes from the books.** Before the covers are drawn, the AI chooses one theme for each version of a book's cover, or for each set of a series' covers, from its research about the books, your notes, the style you chose and the images you pasted: each its own idea, unlike the others and the ones drawn before, so "Generate new ones" brings new ideas. A few kinds of idea are given to it as examples, never as a menu. With a style, pasted images or covers of the library chosen, the look comes from those and the theme is only the idea. Each version and set is named by its theme, in the cover history too. This replaces the fixed kinds of idea taken in turns, which always started with "One central symbol" and kept their own technique even with images pasted and no tags.
- **The check of AI covers looks only for what makes a cover wrong**: words misspelled, missing or extra; type cut off or unreadable; gross defects; and, for a series, a cover that plainly breaks the set's type or look. Everything else is the artist's choice, so a cover is no longer drawn again over a colour or the shape of a detail.
- **Voice samples speak the chosen language naturally.** The ▶ beside each voice in Settings › AI plays a sample made by the voice conversation's own model, in the voice language chosen, instead of the old text-to-speech model, which sounded flat and is being retired by OpenAI.
- **More style tags for AI covers, in less room**: 36 now, from Victorian and Bauhaus to woodcut, risograph, watercolour and cartographic. They are smaller and fill even rows; on a phone they are three rows that scroll sideways.
- **Fewer lines of help in the AI dialogs**: the lines under the progress bars, under the style tags, under the count of covers and above the covers to generate are gone; the labels and the time running say enough.

### Removed

- **The Status filter and the Select books button in "Organize library".** The statuses came from the Android app: "Prepared" only says that Foliore has already written the EPUB it sends and downloads, which it does on its own; "Review" and "Errors" are already marked on the book's cover. Books are still selected with the round marker on a cover, Ctrl-click or Space on a computer, and by holding a finger on a book on a phone or tablet.

### Fixed

- The library no longer scrolls behind an open dialog when the dialog reaches its end.
- While a series' sets were being planned, the label counted every set, also the ones planned already.
- The reader no longer turns the page on Alt+← and Alt+→, so the browser’s own Back and Forward work while reading, and the arrows turn the page again after clicking a button in the reader’s bars.

## [0.15.0] - 2026-12-02

### Added

- **Books from your library as the style of the details.** "Search metadata › AI" and "Fill in with AI" in "Edit in batch" list the books the library has of the series, then the others by the same authors, and you can tick up to six whose details are already the way you want them. The AI then writes the book the same way: the series' name exactly as they write it, continuing their numbering, the same title pattern, the same form of the authors' names and the publisher, the same tags in the same language, and an About of the same voice and length. It takes only their style, never their facts, and never gives a book a series it isn't in. In a batch of several series, each book gets only the ticked books of its own series or author.
- **Every AI cover is checked before you see it.** Once a cover is drawn, the text model looks at it: every word against the title, author and volume mark it must carry, letter by letter, with no stray text; the typography; defects such as artifacts, malformed hands or a mock-up instead of a flat cover; and, for a series, the set's plan and the look of the covers it must match (the set's first cover, or the library covers you ticked). A cover it finds wrong is drawn again from the start with what to get right, never edited (an edit loses quality), and checked again, at most twice. Under each cover a short note says what was checked, how many times it was drawn again, or the problem that is left.
- **The first cover of a set can be redone** in "AI covers", not only the others. The set's other covers, drawn from the earlier first one, stay and are marked, with a button to draw them again from the new one; nothing is redrawn without asking, since every cover costs on your key.
- **A cover history.** Every cover a book gets is kept: the one its EPUB came with, one sent from the computer, found in a catalog or on the web, and every cover the AI draws or improves, also the ones not used. **All covers**, in the account's menu, shows them by series and book, with where each came from, when, its size and the AI's check; **Cover history** on a book's page (in place of "Cover from the EPUB") shows that book's. Search by book, author or series, or show one kind only. A cover can be used as the book's cover again, downloaded or deleted; the one a book uses can't be deleted. A book whose cover changed before the history began can bring its EPUB's own cover back into it. The history shares its files with the book's cover, so nothing is stored twice, and a book deleted for good takes its covers with it. The covers books have now start the history when Foliore is updated.
- **A conversation beside the AI covers.** The covers are still asked for from the options as before; then, on a computer, a column at the dialog's right shows what the AI found about the book (in the page's language, with the research itself one tap away) and each version with what its check found, and you ask for changes there: "VOLUME 4 larger at the foot on both, and version 2 in dark blue". A clear request is drawn again at once as new versions, from the start (never edited), keeping what you didn't ask to change, and checked again for the change too; a request that could be read two ways gets a question first, and a question gets an answer. The new versions join the others, newest first, and the earlier ones stay in the cover history. On a phone the covers and the conversation are two tabs. The conversation is sent the same way each time, with the covers as small previews, so OpenAI reads what was said before from its prompt cache: a question and its answer cost cents, and a cover drawn again costs as much as a new one.
- **A conversation beside the AI preview of a book's details**, in "Search metadata › AI", the same way: the first preview comes from the options as before, with a short note from the AI on what it found and what it was unsure of, and then you ask in the conversation: "it's the fifth of the series, and a shorter About". The AI makes the preview again with only what you asked changed, and the fields that changed are marked in it and listed in the conversation; a question gets an answer, and nothing is applied to the book until you apply it.
- **A conversation beside "Fill in with AI"** in "Edit in batch". Once the books are filled in, you ask for changes to any of them in the conversation: "volumes 2 and 3: a shorter About", "the series is called Saga of Maps". The AI changes only the books you meant, keeping the batch alike, and the answer lists each book that changed with its fields; a tap opens it in the list, marked. A question gets an answer, and nothing changes in the library until you apply.
- **A conversation beside the AI covers of a series** in "Edit in batch", the same way. Ask for a change to a set's look ("set 1 in dark blue") and it is drawn as a new set beside the others, from the set it changes; ask for a change to some covers ("in book 2, the volume larger") and only those are drawn again, in their set. New sets, from the options or the conversation, join the ones drawn, newest first, and any cover opens large. In the conversations beside covers and details, the box to write in comes in once the AI has answered for the first time, so until then the options' button is the only one to press.
- **Reference images for AI covers.** Paste an image into the cover notes or the conversation, drop it there, or pick it with the image button (handy on a phone): a painting whose palette you like, lettering, a photo of a place. Up to four go with a request or a message, as small thumbnails you can take out. The plan of a series and every cover drawn get them, told to take what your notes or message say (or their overall look) and never to copy their words or the image whole; a change asked for in the conversation keeps the images it was drawn with. The page makes them smaller before sending, and the server keeps them, sealed, for a few hours.
- **A conversation about the book in the reader.** Select a passage and tap "Ask the AI", or tap ✦ in the reader's bar, and ask what a passage means, who someone is or what happened before. On a computer the conversation is a column beside the book; on a phone, a sheet from the bottom. The AI looks in the book itself (it searches it, reads a chapter, sees the contents), and grey lines show where it looked. The book stays in the browser: only what the AI looks at is sent. "Up to where I am", the default, keeps it to the furthest place you reached, its own knowledge of the book included, so it spoils nothing; "Whole book" lets it see all. Answers link to the passages they mean, and "Go to the passage" opens one in the book, marked. It uses the model and effort of "Chat about books" in Settings › AI, lasts while the book is open, and goes to OpenAI the same way each time, for the prompt cache.
- **Talking about the book by voice.** The waves button in the reader's conversation starts a voice conversation: ask aloud, and the AI answers aloud, looking in the book the same way and keeping to the same limit, with what each of you says written in the conversation as you go. A line moves with the voice (grey while it listens, brass while it speaks); the keyboard button writes a message without hanging up, the microphone button mutes you, and the red button ends it, leaving what was said in the conversation to go on from in writing. It uses the voice model, language and voice of Settings › AI. Your OpenAI key stays on the server, which only starts the call; the sound goes between the browser and OpenAI. Only the reader's page may ask for the microphone.
- **A model and effort for each use of the AI**, in Settings › AI, in groups: Covers (text model and effort, image model and quality), Metadata (model and effort, with the language of the tags and About, which moved there) and Chat about books (model and effort, low by default so answers come quickly). Each one is the newest model on your key unless you choose one. **Voice chat** has its own model, from the Realtime models your key lists, a language of its own (the interface's, the book's or any of 28, so the interface can be in English and the voice in Portuguese) and the voice, each with a ▶ that plays a short sample in that language; a sample is made once and kept.
- **Covers seen large.** A magnifier on each cover the AI drew, found or improved, on the covers in the conversation and on the cover chosen in the cover history opens it over the whole screen, to check its words and details at size. The arrows, the keyboard or a swipe go through the others, and "Choose this one" chooses it.
- Servers on 0.12.0 or newer update to this version from Settings › Updates; older ones install it by hand once.

### Changed

- **AI covers cost less.** What the AI finds on the web about a book before drawing its covers is kept with the book, so more covers, another set or a cover drawn again start from it without searching again; it is searched again only when the book's title, authors or series change, and it goes with the book when the book is deleted. Requests to the text model now carry a prompt cache key and put first what they share (the instructions, the covers a set must look like, the set's plan), so OpenAI reads that part from its prompt cache, at a fraction of the price, for every cover of a set and every check of a cover drawn again.
- **Fewer lines to read.** The AI dialogs and a book's covers page leave out the explanations under titles and boxes that said nothing you needed; the progress of drawing says only how long a cover takes, and the books or covers chosen as the style say how many.

## [0.14.0] - 2026-12-02

### Added

- **Covers from your library as a series' look.** When covers are drawn for a book of a series, or for several in "Edit in batch", the covers the library already has for the series' other books show up, and you can tick up to four that have the look you want. The plan of the set reads them and keeps their typography, layout, palette, technique and numbering, and every new cover is drawn from them as one more volume, continuing the numbering. This is the only time a cover from the library is shown to the AI, and only the ones you tick. Useful when books of a series arrive at different times, or a new volume comes out. Without any ticked, covers are drawn as before.
- **A resolution for "Improve cover"**: the same as the cover's, 1.5 times or twice as large, each with the size it makes, next to the cover's own size. A cover smaller than the image API's standard size (1024 × 1536 for a 2:3 cover) comes out at least that large, and the larger scales start from there. Sizes beyond what the API draws (3840 pixels on the longer side, 8.3 megapixels) are turned off, and so are the larger scales with an image model before GPT Image 2, which draws only its standard size. Covers larger than 1024 × 1536 come back as JPEG, so they fit the answer.
- **The server's PHP in Settings › Updates › Installation**: its version and the checks of the installer again (the extensions Foliore needs and the ones it uses, the limits on memory, time and request size), plus the command line PHP that runs AI requests in the background. Hosts change PHP after Foliore is installed, and choosing another PHP version often turns extensions off: Foliore notes what changed (for example "8.3.14 → 8.4.28 · sodium turned off") and shows it there for 30 days.
- **A banner when PHP is missing an extension Foliore needs**, on every screen and on the sign-in page, saying which one and where to turn it on; and, for administrators, one when a change of PHP turned off an extension Foliore uses, until one of them opens Settings › Updates. An update doesn't start while an extension Foliore needs is off.
- **Delete all** in the quarantine (Settings › Updates › Installation), after a confirmation, when it holds more than one item.
- Servers on 0.12.0 or newer update to this version from Settings › Updates; older ones install it by hand once.

### Fixed

- **The bottom bar's glass blurred nothing behind it** on phones whenever a book stood in its middle (Continue in the library, Read on a book's page): the glass around the book was drawn inside the bar, which the page transition's name cut off from the page behind it. The bar is now named only while the screen changes, and its glass blurs exactly like the header's.
- **"Something went wrong on the server" when PHP lacks an extension.** After a host moved to PHP 8.4 with `sodium` turned off, large covers showed the generic cover and no EPUB downloaded, with only "The details are in the PHP error log". Errors now name the extension to turn on ("This server's PHP is missing its sodium extension…"). Nothing was lost: the books open again as soon as it is on.
- **AI requests cut short by the host.** "Fill in with AI" in "Edit in batch" could end with "The server sent an unexpected answer" and books without a preview. Hostinger's LiteSpeed stops every PHP process of the web server at 120 seconds, whatever `max_execution_time` says, and a request with a web search on a recent model at medium effort takes longer. AI requests now run in the background: the server answers the page at once and does the work in a command line PHP process of its own, which the web server doesn't stop, and the page follows it until it ends. Where that process can't start (no `proc_open` or command line PHP), the work goes on after the answer in the web server, and on LiteSpeed the included `.htaccess` keeps it going (`noabort`). See "Hosting notes" in the README.
- A request the server or a CDN stopped now says so ("The server ended the request without an answer…", "The server stopped this request before it ended…") instead of "unexpected answer".
- In a batch, the passage from the middle of each book reached only a single book's request; it now reaches the batch's too.

### Changed

- **The About text in simple HTML.** The AI writes the About as HTML, which the EPUB's description holds and reading apps show: its paragraph, italics for titles of works and foreign words and, rarely, bold. The server keeps only `p`, `br`, `em`, `i`, `strong` and `b`, without attributes, and any other tag gives way to its text. The book's page now shows the italics and bold of any description, and applying the About dialog without changes keeps its HTML.
- **"Fill in with AI" fills in one book per request**, two at a time, the first book of each series before the others, which get the books already filled in as examples. Each request is shorter, a book that fails doesn't take others along, and progress moves book by book.
- **Notes instead of "Edit prompt"** for the AI metadata, as for covers: a box for what to change or keep (tags in English, the series' name, original titles), which comes before the built-in instructions. The same notes serve one book and a batch while the page is open.
- **The result of an update, a going back or a fix closes by itself.** Once it has been on screen for a moment it stays while the page is open, and the next visit doesn't show it again. A failure stays until it is closed.
- **Password fields have an eye inside them** that shows or hides the password, instead of a "Show" button beside them, and they are as wide as the other fields. The eye leaves the focus in the field, so a phone's keyboard stays open.
- The sign-in help no longer says that 0.1.0's user name was "admin".
- **The header and the bottom bar stay put at the ends of the page** on phones and tablets: the page no longer stretches or bounces past its top or bottom (which also turns off pull-to-refresh in a browser tab).
- **Covers are kept up to 2560 × 3840** instead of 1400 × 2100, so an improved cover keeps its resolution. This applies to covers set from now on, imported or uploaded; the thumbnails in the grid stay as they were.

## [0.13.2] - 2026-12-02

### Fixed

- **Making a new recovery key** in Settings › Security takes two clear steps now: the button first, then your password in a field of its own that opens focused, with "Make the key" and "Cancel". Before, its password field sat right under the ones of "Change password", and an empty one only got the browser's "Fill out this field"; now the page says to type the password there.

## [0.13.1] - 2026-12-02

### Fixed

- **Updating and fixing the installation on hosts that turn off some PHP functions.** On servers where `link()` is turned off (as on some shared hosting), the copy kept before an update or a fix stopped with "Call to undefined function link()". The copy now leaves the books where they are (an update never changes them) and, going back to a copy, copies the files instead of linking them. `set_time_limit()`, `ignore_user_abort()`, `disk_free_space()`, `posix_geteuid()` and `tempnam()` being off no longer stops anything either.
- After a step failed before any file changed, the page said everyone else saw "Updating". The site is open then; the page now says so, with Try again and Cancel.
- An update or a fix that stopped before changing anything is dropped once another version is installed by hand, instead of offering Try again, which would have put the old version's files back.
- Servers where 0.13.0 stopped with that error install this version by hand once; the others update from Settings › Updates.
- **"Create a new recovery key" stayed greyed out** when the browser or a password manager filled the password without telling the page. The button is now always active, the password is read from the field itself, and the browser asks for it when the field is empty. The field is labelled "Current password". "Change password" reads its current password the same way.

## [0.13.0] - 2026-12-02

### Added

- **Check and fix the installation**, in Settings › Updates › Installation. Foliore compares its folders with the list of files of its release (each with its SHA-256) and lists what doesn't match: release files missing or changed, files an older version left behind, scripts and web server rules where none belong (in the data folder above all), libraries, ZIPs and backups that anyone could download from the site's folder, another copy of Foliore or its files uploaded to the wrong folder, the Docker or source package's files, and files and folders that any user of the server can change. It checks by itself after each update and once a day when the page opens, without asking GitHub.
- **"Fix what is ticked"** keeps a copy first, as an update does, downloads the same version again from GitHub (checked against its SHA-256) and puts its files back, moves what was ticked to a quarantine and takes away the write permission nobody needs. What looks like Foliore's comes ticked; what may belong to another site or to the host comes unticked, and an edited .htaccess stays unless ticked. If anything fails, it is undone.
- **Quarantine**: what a fix takes out is kept in the data folder, where visitors can't open it and nothing runs, until an administrator puts it back or deletes it.
- Servers on 0.12.0 update to this version from Settings › Updates; older ones install it by hand once.

## [0.12.0] - 2026-12-02

### Added

- **Update from Settings › Updates.** Administrators see the versions on GitHub with what changes in each, and update in place with one button, without downloading the ZIP and uploading it. Before any file changes, Foliore keeps a copy of its code, its configuration and every account's database (the books are linked, not copied); it then replaces its files, brings every account's database up to date and checks that each one opens. Everyone else sees "Updating" for those few seconds. If something fails once the files have changed, the update undoes itself, and if the new version doesn't even start, the page puts the previous one back. This version is the first with the updater, so it is installed by hand once, as before; the versions after it update from Settings.
- **Go back to an earlier version.** The last three copies are listed under Backups; going back to one says what changed since in all accounts (books imported, books edited, reading positions, accounts) and keeps a copy of the present first. The databases go back only when the update changed their format.
- A dot on Settings, and a line in the menu, when there is a new version. Foliore looks once a day (it can be turned off) or when an administrator checks.
- On a server where PHP may not write Foliore's files, the page lists what it can't write and how to update by hand; in Docker, how to rebuild the image; in a Git clone, `git pull`. `'updates' => false` in `config.php` turns the updater off.

### Changed

- **A series' covers are planned together before any is drawn.** After researching the books, the text model chosen in Settings plans each set as a whole: the exact type of the title, subtitle line, author and volume mark (typeface, weight, case, size, colour and place), how every title is split into lines, the grid, the palette, the technique and the recurring element, and each cover's words and motif. Every cover of the set is drawn with that plan, so the lettering no longer drifts from one volume to the next.
- **Every cover of a set is drawn from the set's first cover**, never from another sibling, and the image model is asked to keep the first cover's details as closely as it can. A cover it could only draw from words says so ("Not from the model cover: redo it").
- **Settings, AI lists only the general-purpose models**: each version with its tiers (such as GPT-6.2 Astra and Sol, GPT-6.1 Terra, GPT-6 Luna, or mini), and GPT Image with its own (Sunburst, Flare). Models for one field (health, finance, cyber, code, voice and the like) are left out.
- The covers' dialogs say which model researches and plans and which one draws.

### Fixed

- **"The newest" picks the newest model again.** With OpenAI's tier names (gpt-6.2-astra, gpt-image-2.6-sunburst) it fell back to the last model without one, such as GPT-5.5; it now takes the best tier of the newest version.

## [0.11.0] - 2026-12-02

### Added

- **Choose the AI's models** in Settings, AI: the model that writes the text and how much it thinks (low, medium or high effort), and the model that draws the covers and their quality. The lists come from your OpenAI API key, so a model OpenAI releases later shows up without a new Foliore. "The newest" is the default for both and picks the latest model of each kind when the request is made; the key's list is asked again once a day. A key that can't list its models uses the last list it gave, or the models Foliore was tested with.
- The AI's dialogs say which model they use, under "Uses your OpenAI API key".
- **Style tags and notes for the AI's covers.** Classic, retro, typographic, minimal, illustrated, photographic, painterly, collage, modernist, Art Deco, pulp, gothic, printmaking, surreal, abstract and playful mix as you like, and a box of notes says anything else (colours, an object, the lettering); the notes come first. They replace "Edit prompt" in the cover dialogs, are open from the start, and stay as chosen while the page is open.
- **One to four versions of a cover at once.** Each version starts from its own kind of idea (a central symbol, the lettering, a place or mood, a pattern, a visual metaphor, a detail) and, with no style tags, its own kind of technique, so the versions differ from each other; "Generate new ones" brings other kinds. They are drawn two at a time.
- **Series covers in one to four sets.** In "Edit in batch", "AI covers" draws each set with its own theme; within a set, the first book's cover is drawn first and is the model of the others (the same lettering, layout, colours and technique, with only the scene, the title and the number changing). Keep the set you like best, with the covers you leave ticked; a single cover of it can be drawn again.
- **Improve a book's cover.** In a book's AI covers, "Improve" redraws the cover the book has at a high quality and keeps everything as it is: the lettering, the image, the colours and the layout. An optional box says what to change, such as a publisher's logo, a price sticker or a scan's stains to remove; with it empty, nothing changes.

### Changed

- **The About text is written as if by the book's own author**: original, in the author's voice and rhythm, and without spoilers. For that the AI also reads a passage from the middle of the book (not the beginning, which is often a foreword or someone else's introduction), only as a sample of the voice: it is told never to tell what happens in it. It no longer copies or paraphrases publisher blurbs or reviews from the web.
- **Covers are drawn as by a first-rate cover designer.** Every AI cover follows one brief: a flat, print-ready cover whose typography carries the design and fits the book's period, genre and voice; an image built from an idea of the book's world rather than a literal scene; no stock-photo look, no genre clichés and no glossy AI look; no spoilers. The covers of a series share one visual system with a recurring graphic element, and the volume can be marked by its number or by a graphic element.
- **Before drawing, the AI researches the book on the web**: its genre, setting, tone, motifs and symbols, how its covers usually look (to avoid that) and a fitting typographic direction, once per book while the page is open. The covers start from that.
- **New covers are new.** A cover already in the library is never sent as the model: "Use a book's current cover as the model" is gone from the series covers, and an earlier AI cover of the series is followed only when "Follow the look of…" is ticked.
- **The text is written with a medium effort** by default, instead of low, so it is better but a little slower. "Fill in with AI" for several books now sends three books per request with a medium effort and two with a high one (four with a low effort, as before), to finish within the server's time limit.
- **No row of buttons ends in a gap.** Where buttons or choices sit side by side and the last ones wrap onto a row of their own, they share that row's whole width: the cover's buttons on a book's page (a third one takes the whole line), the choices of "Organize library" (Series under the sorts), and, on a phone, every row of several buttons or choices, such as the reader's font choices or the two buttons under Connected browsers in Settings.

### Fixed

- **The cover shows whole in the reader.** A cover page could lose a strip at the bottom, or leave the first page blank and move to the second, when the book's own layout (Calibre's picture box, margins around the image, the image set in a line of text) made it a little taller than the page. The cover page now takes the page's height at most, with nothing around it, in pages and in scroll alike. A page that holds only the book's cover image, or only one picture as the book's first page, counts as the cover page too.
- **Tapping the cover turns the page.** It no longer opens the cover in the image viewer, which got in the way of the first tap of the book; the other pictures still open.

## [0.10.1] - 2026-12-02

### Changed

- **A book's metadata shows as text** (each field's name and value, with a dash for an empty one) until "Edit", next to the Metadata heading, opens the boxes of every field; "Done" closes them again, and saving does too. Looking the metadata up and the cover's buttons (Replace cover, AI cover, EPUB cover) show while editing. Applying what a lookup found opens the boxes, to check it before saving.
- **Full screen in the reader is only the book.** The faint button in the top corner that brought the bars back is gone; a tap in the middle of the page (or Esc) brings them back, as it already did.
- **A book's page no longer shows a status label** (Imported, Edited, Prepared…) under its title and author: without the Google Drive sync it said nothing useful. A book that needs a review or has an error still says so on its page and in the library.
- **On a tablet and a computer, the title and author sit right under the cover**, instead of at the foot of the column when the cover is narrower than the column is tall.

### Fixed

- A book without a cover image no longer shows its title and author underlined on its page.

## [0.10.0] - 2026-12-02

### Added

- **Fill in several books with the AI at once.** In "Edit in batch", with an OpenAI key saved, "Fill in with AI" fills in every field of the chosen books together. The books of a series (or, without a series, of one author) go to the AI as one set, in reading order, so the titles, the series name, the tags and the About text follow one style across the series, and the About of a later volume doesn't give away how the earlier ones end. A long list goes in parts of four books, and each part receives the books already filled in as examples. Every book shows a preview with what changes before anything is saved, and each can be left out.
- **Covers for a whole series.** "Covers for the series" draws two style options for the first book, or starts from a cover you choose, and then draws the other books from it, in the same style, with each book's own title. Every new cover shows next to the current one, and you choose which to use.
- **Language of the AI's text** in Settings, AI: the tags and the About text can be written in each book's own language (the default) or in the app's language.

### Changed

- **The AI fills in every field to one standard**, also the ones that already have a value, as the person asked: the title as published, without the series or the volume, the authors written the same way in every book, the series as its publisher names it, the language as a code (shown by its name) and the tags as the book trade's Thema subject categories, by their readable names, with 1 to 3 genres and at most 3 subjects. Tags already in the library are reused with the same spelling. The preview still shows every change before it is saved.
- **The installed app opens in the account's theme.** The screen Android shows while the app starts took the paper colour whatever the theme, and flashed light before a dark library. Now it is dark with the dark theme (and with the darker background, if chosen), light with the light one, and dark when the theme follows the system, because that screen has a single colour. An app already installed picks the colour up when the browser next refreshes its manifest (Chrome does it about once a day), or when it is installed again.
- **On a phone and an upright tablet, the library's header stands on the sides of its books.** The title starts where the first column of covers does and the + of Import ends where the last column does; the books stay where they were. The app's icon next to "Foliore" stays only in the header of a computer. The search box and the header of a selection follow the same sides.

### Fixed

- **A share link no longer outlives its book.** Deleting a book for good (from the Trash, by emptying the Trash, or when its 30 days there run out) takes it out of the account's share links and deletes its copies from the server. A link left with no book stops working; in a link with several books, the others stay. A book in the Trash can still come back, so its links go on working until it is deleted for good.
- **Coming back from a book, the library is exactly where it was.** The covers took their shape only when their images arrived again, which moved the rows after the list had been put back, a little up or down; with the browser's back button the book's page also jumped before leaving. The library now knows each cover's proportions beforehand, which also keeps the list still while covers load. The place is kept after reading the book too, and a list left at its top comes back at its top.
- Chrome on Android no longer flashes a blue box over a book, a button or a tab when it is tapped.
- While books are being selected, the line under the header is on the header's edge, not 4 px under it.

## [0.9.2] - 2026-12-02

### Changed

- **A book's page opens at once.** It shows what the library already knows (the cover, the title and the other details of the list) while the rest arrives, and a book opened a moment ago shows right away, without asking the server again. A tap on a book starts loading it while the finger is still down.
- **Editing a book's details no longer makes the reader start over.** The reader shows the book's text, pictures and cover page, not the title, authors or description kept inside the file, so after an edit (by hand or with the AI) it opens the same EPUB as before: the server does not prepare the book again and the browser does not download it again. A new cover still goes into the book you read. Export, Kindle and share links send the book with its current details, as before.
- **The reader opens with one request**, started as the page loads, while the copy kept in the browser and the reader's scripts are read at the same time.
- **The library and the book on screen start loading with the page**, next to the check of who is signed in, so coming back from the reader takes one wait less.
- The server does less on every visit: a book's page reads only that book's reading progress, the library's list checks the Trash's dates without reading its books, and the database's journal mode is set only once.

### Fixed

- **Opening and closing a book quickly, several times, no longer piles up work on the server.** Each opening decrypted the whole book, rebuilt it and encrypted it again, all at the same time, which on a small host could leave the page loading for a long time or end in an error. Now one request at a time prepares a book, and the others wait for it and use its EPUB.
- A request that fails on the way, or that a busy host turns away for a moment, is asked again before an error shows. Only requests that change nothing are repeated.
- When the database is held by another request for too long, the server now says it is busy for a moment, and the page asks again, instead of an unexpected error that pointed to the PHP error log.
- Preparing or importing a large book may take up to five minutes on a slow host, instead of the host's default limit (often 30 seconds), where the host allows it.

## [0.9.1] - 2026-12-01

### Changed

- **The status bar of the app installed on Android** is black where the browser paints it itself, which is Firefox and, for now, Chrome. Until now it took the paper colour from the app's manifest, which Firefox kept under the dark theme too. The strip under the app that those browsers paint the same way is black as well.
- Where the browser draws the installed app under the status bar, **the header's glass reaches the top of the screen** and the books pass behind the clock; in the reader the clock stays on plain paper. Chrome on Android does this today only with `chrome://flags/#web-app-short-edges-cutout-mode` set to the option that includes standalone apps.

## [0.9.0] - 2026-12-01

### Added

- **Share books**: **Share** on a book's page, and on books selected in the library. On an Android phone or tablet the system's share menu opens with a link, to send by WhatsApp, e-mail or a message; whoever opens it sees the cover, title and author and downloads the EPUB without an account. In Safari on an iPhone, iPad or Mac the EPUB itself goes to the share menu. On a computer the link is shown to copy.
- A share link works for 7 days and holds up to 50 books. The server keeps a copy of each book for it, encrypted with a key that only the link carries. **Settings → Sharing** lists your links and ends any of them at once. The format is in `docs/sharing.md`.
- **A photo for your account**, chosen in the new **Settings → Profile**. It takes the place of your initial in the account's menu and in the bar at the bottom, and administrators see it in **Settings → Accounts**.
- **Continue** in the bar at the bottom, on a phone and a tablet held upright: the cover of the book you are reading stands in the middle of the bar, which rises around it, and opens the book where you left off. A line along the cover's foot shows how far you are.

### Changed

- **A book's actions are in the bar at the bottom** on a phone and a tablet held upright, between Library and your account: **Kindle**, **Read** (or **Save**, while there are changes) in the middle, and **Share**. They no longer take a strip of their own above the bar. **Export** is with the file's details on the book's page, and in the header on a computer.
- **Selecting books has its own header and bar**: the header counts the selected books, with a button to stop and one to select all the books shown; Edit, Kindle, Share and Delete are in the bar at the bottom on a phone or tablet, and in the header on a computer. They come in one after the other.
- The Library's icon in the bar at the bottom is the same as in the computer's header.
- The privacy notice covers share links and the account's photo.

## [0.8.1] - 2026-12-01

### Changed

- **The bar at the bottom holds Library and your account** on a phone and a tablet held upright. Your account, with your initial and name, opens a menu with Settings, the Trash and its number of books, Install the app (when the browser offers it) and Sign out: a sheet from the bottom on a phone, a small menu over the button on a tablet. The phone's Back closes it.
- The thin strip at the bottom of a computer's screen shows the version as **Foliore 0.8.1**, without "Web".

### Fixed

- The names in **Settings → Accounts** were hidden in windows 840 to 1099 pixels wide.

## [0.8.0] - 2026-12-01

Foliore Web is now the main Foliore. The Android app is discontinued (its code stays open source), and Foliore Web installs as an app in its place.

### Added

- **Install as an app** on a phone, a tablet or a computer: Foliore Web has an app manifest and icons, and opens in its own window. Chrome, Edge and other browsers that offer it get **Install the app** in the empty library, in the account's menu and in the new **Settings → App**; on an iPhone or iPad, Safari's **Add to Home Screen**. Installing needs HTTPS.
- **Opens without a connection**: a service worker keeps the page and its scripts for each version, and the last lists of the library, the covers and the details of the books, which answer when the server can't be reached. A bar at the bottom says when there is no connection.
- **Reads the books you opened without a connection**: the last 20 are kept in the browser and open where you left them. A place reached offline goes to the server when the connection is back, unless another browser read further meanwhile. Opening a book kept in the browser no longer downloads it again when it has not changed. While offline, the books not kept are faded in the library. **Settings → App** shows the books kept and deletes them; signing out, or another account signing in, deletes everything the browser kept.

### Changed

- **A tablet held upright keeps the app's tablet layout**: the bar at the bottom with Library, Trash and Settings, and the book's actions beside them on its page. The header with the navigation is for computers and tablets turned sideways.
- **The Trash is in the bar at the bottom** on a phone and a tablet, in place of Sync, with its number of books.
- The browser's bar takes the colour of the app's theme, and of the page in the reader.

### Removed

- **Sync with Google Drive**: the library no longer syncs with the Foliore app or with other installations. Everything lives on your server; books synced before stay. The Drive folder is left as it was, and the release ZIPs no longer carry a Google sign-in.
- **Settings sync** (the Kindle address, the sending server, the SMTP password and the OpenAI key with a passphrase) and the **reading positions channel** with other devices.
- The sync state on books, the library's **Synced** and **Conflicts** filters, and the device ID in **Settings → About**. Upgrading deletes the sync's records from the database.

## [0.7.1] - 2026-12-01

### Fixed

- On a computer, **Library** and **Read** had the same icon side by side on a book's page. Library now shows a stack of books; Read keeps the open book, as in the app.

## [0.7.0] - 2026-12-01

### Changed

- **On a computer, the Trash is in the strip at the bottom**, in place of the source code link, with its number of books. The source code is still in **Settings → About**.
- **Library is on the right of the header**, before the page's buttons; Foliore and the page's name stay on the left.
- **The header's buttons have no background**: the pointer makes a name bold or an icon darker, and the page's place shows in the accent color. Only the account keeps its pill. On a book's page, Export and Kindle are icons and Read is a text button.

## [0.6.0] - 2026-12-01

### Changed

- **The header holds the navigation on a computer** (840 pixels wide or more): **Library** and **Trash** on the left, the Trash with its number of books, and the page's buttons and your account on the right. The account's menu opens **Settings**, syncs now (or sets up the sync) and signs out, and shows a dot when the sync needs you. The bar at the bottom becomes a thin strip with the last sync, **Sync now**, the version and the source code. The header lines up with the covers on both sides. On a phone nothing changes: the bar at the bottom stays, as in the app.

## [0.5.0] - 2026-12-01

### Added

- **Select several books in the library** the way file managers and photo apps do: a round marker appears on a cover under the mouse, and clicking it, or Ctrl-clicking (⌘-clicking) a book, starts selecting. Click to add or remove books, Shift-click to select every book between two, Ctrl+A (⌘A) for all the books shown, Esc to stop, and Space for the book under the keyboard. On a phone, hold a finger on a book, as in the app. The bar offers **Clear selection** once everything shown is selected, and the batch actions are as before: edit together, send to the Kindle and move to the Trash.

## [0.4.0] - 2026-12-01

### Changed

- **Signing in always asks for the user name and the password**, also while there is only one account. The sign-in page remembers the last user name used on that browser. After an update from 0.1.0 the user name is **admin**, unless it was changed in **Settings → Accounts**; the sign-in page says so under **Forgot your user name or password?**
- **Settings on a computer** lists its groups on the left (Appearance, Kindle, AI, Google Drive, Trash, Security, Accounts and About) and shows one at a time. The password, the recovery key and the signed-in browsers are together under **Security**. On a phone, Settings stays one page, as in the app.

### Fixed

- The account made by the installer showed "Has not signed in yet" in **Settings → Accounts**.

## [0.3.0] - 2026-12-01

### Added

- **Settings → Appearance → Dark theme background**: Standard, as before, or Darker, a little darker (not black) for screens where the dark theme looks light. It applies to the whole app and to the reader's dark page, and each account keeps its own choice.

## [0.2.0] - 2026-12-01

### Added

- Accounts for several people ([docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md)). Each account has its own library, Google Drive, Kindle, AI, language and theme, and its books are locked with its own password and recovery key, so not even administrators can open someone else's books.
- **Settings → Accounts**, for administrators: create an account with a temporary password, rename it, make it an administrator or a user, reset a forgotten password and delete an account with its library. There is always at least one administrator.
- At the first sign-in with a temporary password, the person chooses their own and gets their recovery key. After a reset, they type their recovery key to keep their books, or start over with an empty library on the server; nothing is deleted from Google Drive.
- The installer asks for the administrator's user name.

### Changed

- Updating turns the password of an installation from 0.1.0 into the administrator **admin**, with the same password and library; signed-in browsers stay signed in. While there is only one account, signing in still takes just the password.
- Sessions, signing out other browsers and the browser count in Settings are per account.
- **One continuous scroll.** In scrolling mode the whole book reads as a single scroll, as in the app: the chapters around the one you are reading join the same page above and below as you get near them, with a small mark between them, and nothing reloads. The footer, your position and bookmarks follow the chapter you are reading.

### Removed

- Support, from Settings and from **Generate covers**, and the server route that sent its messages. Help and problem reports go through the repository's [issues](https://github.com/JohanKRS/foliore-web/issues); the Terms of use say so, and the Privacy notice no longer has a Support section.

## [0.1.0] - 2026-12-01

The first release. It has the features of Foliore for Android that make sense on a server, and syncs with the app through Google Drive.

### Added

- Installer that runs in the browser: checks the server, prepares a data folder and confirms from the browser that visitors cannot open it, then sets the password, language and theme.
- SQLite database with automatic, backed-up schema updates. The library tables mirror the Android app.
- Password sign-in with Argon2id, throttling of wrong passwords, 30-day sessions stored in the database, and signing out other browsers.
- Settings for theme, language and password, and an About section.
- Interface in the eight languages of the Android app: English, Português (Brasil), Español, Français, Deutsch, Italiano, 日本語 and 中文（简体）.
- Security headers with a strict Content Security Policy, CSRF protection and `.htaccess` rules for Apache.
- Tests on PHP 8.1 to 8.4. Each release has two ZIPs, built by GitHub Actions: `foliore-web-<version>.zip` holds only what runs on the server, to upload as it is, and `foliore-web-docker-<version>.zip` adds the Docker setup, the README, the changelog and libmobi's sources.
- Scripts, styles and translations are requested with a version stamp, so an update reaches browsers even through a host's cache.
- Importing EPUB files from the browser, with a button or by dragging files or whole folders onto the page. Books go up in parts that fit any host's upload limit and resume after a lost connection. The same file twice is skipped; the same book content with other metadata or cover opens a review where you choose which copy stays, as in the app.
- Encrypted storage: originals, prepared EPUBs and covers are encrypted with keys that only the password or the recovery key can open. The recovery key is shown once at installation, and Settings can make a new one.
- The library: whole covers in their own proportions, in rows that line up under their tallest cover, as in the app, search by title, author or series, status and series filters, the app's sort orders, a cover size on computers (the number of books per row follows the window) or 1 to 4 books per row on phones (2 by default), and a choice of title, author and series under each cover. Several books can be selected to edit together (including numbering a series) or to delete.
- The book page: cover, description (one written in HTML shows as formatted text, as in the app), details, technical information about the EPUB and the original files.
- Editing metadata (a language typed by name is saved as its standard code), replacing the cover or going back to the EPUB's own, and downloading an EPUB prepared like the app does, with the metadata and cover shown in the library.
- Sync with the Foliore Android app through Google Drive, in the app's library format: books, edits, covers and deletions go both ways, the app's reading positions are kept, and deleting a book on either side deletes it on the other. Edits made on both sides are merged field by field, or both versions are kept, as in the app. The sync writes library format v5, the app's since its Trash: its first sync upgrades the Drive library, and Foliore for Android 1.0.2 or earlier stops syncing with it until it is updated.
- Google sign-in from Settings with Foliore's own Google client, included in the release ZIP. The sign-in is sealed with the library key and is never revoked on disconnect, so the app stays signed in.
- The sync runs while the library is open: on opening it, shortly after changes, when the tab comes back into view and on request, a few seconds per request so it fits any host's time limit. Its progress shows on the line above the bottom bar, as in the app.
- If the Drive library was deleted or emptied elsewhere, the sync pauses until you choose to recreate it from this library, as in the app.
- The reader, the same as the app's: pages or scrolling (which runs on from one chapter into the next, and goes back to the end of the previous one with a pull or a turn of the wheel up at the top), paper, light and dark themes, the book's formatting or your own font, size, spacing and margins, the table of contents, search with highlights, bookmarks, notes and images in a box, links that ask before leaving, a full-screen mode, and fixed-layout books scaled to the window. Each chapter opens in a sandboxed frame without the book's scripts, and shows only once it is laid out in the reader's theme, so turning to another chapter does not flash.
- Reading positions and bookmarks in the app's records, carried by the full sync both ways.
- A light reading sync, shared with the app ([docs/reading-channel.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/reading-channel.md)): leaving a book or the tab sends a small file with this library's positions and bookmarks to Drive, and opening a book reads the other devices' files and offers a newer position from another device.
- Reading progress: a bar under each cover shows how far the book was read here, the book page offers **Continue reading**, and the library can sort by **Recently read**, as in the app.
- The look of the Android app: its ivory, ink and brass colours (and its dark theme), Cormorant titles, the ornamented top bar, a bottom bar with Library, Sync and Settings, the book page laid out like the app's **Edit book** screen (cover and title, about, metadata with icons, sync details, and Read or Save and Export in the action strip), the two-pane layout on wide screens, the app's icon, and the app's move between the library and a book: the page slides in from the side while it fades, the bottom bar stays, and the book's actions rise into it on a phone or fade in beside Library, Sync and Settings on a larger screen.
- Send to Kindle by e-mail, from a book's page or for books selected in the library, through your own SMTP sender, as in the app: the Kindle address and sender are set in Settings, the SMTP password is sealed with the library key, TLS is required and its certificate checked, several books go in as few e-mails as fit, and a send that broke midway is reported as not confirmed instead of being repeated.
- Settings that travel between installations through Drive ([docs/settings-sync.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/settings-sync.md)): the Kindle address and SMTP sender go with the library, and the SMTP password and OpenAI key only go encrypted (AES-256-GCM, key from a passphrase typed once on each installation). The passphrase can be changed for every installation, or replaced when it was forgotten.
- Optional AI with your own OpenAI API key, as in the app: an AI tab in **Search metadata** with a preview of the book's details checked on the web, and **Generate covers** on the book page to draw two new covers in different styles or find published ones. Found covers are downloaded by the server from public addresses only, and a drawn cover that is used becomes the visual reference for the next books of its series, shared with the app. The key is sealed with the library key and travels encrypted with the settings passphrase.
- MOBI and AZW3 import, as in the app: the browser converts the book to EPUB with libmobi compiled to WebAssembly and the app's markup clean-up, and the server keeps the Kindle file, encrypted, among the book's original files. Books with DRM are refused with their own message.
- Online metadata: **Search metadata** in the editor searches Open Library, Internet Archive and the BnF from the server, ranks the results like the app, completes the chosen one with its edition, series and cover, and applies only the ticked fields.
- About, as in the app: the metadata sources, the bundled libraries with their full licenses, typography and icons, the integrations, the terms of use and a privacy notice written for the web version.
- Support, as in the app, in Settings and in **Generate covers**: only the message goes, from the server, to Foliore's support service, and a message that does not arrive can go by e-mail instead.
- The empty library laid out like the app's, with chips for **Import books**, **Set up sync** and **Set up Kindle**, and links to public domain EPUBs there and at the end of Settings, chosen by language as in the app.
- An optional Docker image on `php:8.3-apache`, built from the unzipped release with `docker compose up -d`: the code is read-only, `config.php` and the library live in a volume, and `FOLIORE_TRUSTED_PROXIES` takes the visitor's address from a reverse proxy. The `FOLIORE_CONFIG_DIR` variable keeps `config.php` outside the code's folder on any server.
- A Trash, shared with the app through the sync (library format v5, [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md)): deleted books stay there for 30 days on every device, with **Undo** right after deleting, **Restore**, **Delete permanently** and **Empty Trash**. A move to the Trash or a restore travels without uploading the book again, and the 30 days end in a sync, so a restore made elsewhere in the meantime counts.
