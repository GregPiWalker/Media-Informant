<p class="help-kicker">Help</p>
<h1>Search</h1>
<p>The video header has two searches. Find a title matches text already on the catalog page. Smart asks Grok a question about titles stored in the library. They do not look up new files on TMDB. Matching a file is the Scan topic.</p>
<nav class="help-onpage" aria-label="On this page">
  <a href="#search-standard">Find a title</a>
  <a href="#search-smart">Smart Search</a>
</nav>

<h2 id="search-standard">Find a title</h2>
<p>The box reads Find a title. Press Enter, or the keyboard search key, to apply it. Clearing the box shows the full catalog again. The clear button does that too. Typing alone waits for Enter.</p>
<p>The match is a case-insensitive phrase against the titles on screen. That includes the show name, episode name, year, genres, picture format, match source, and filename. A show row matches when any episode inside it matches, so a search can reveal the show. List, Poster, and Genre all use this box, together with the type, category, and picture-format filters. When nothing is left, the page says no titles match that search.</p>

<h2 id="search-smart">Smart Search</h2>
<p>Smart sits beside Find a title when an xAI key is saved in Config. It opens its own page. The box is a question, such as science fiction from the 1980s with time travel. Send asks Grok. A later message stays in the same conversation. A narrower question drops titles from the previous answer that no longer fit. New search starts over, and asks before discarding a conversation that already has messages.</p>
<ul>
  <li>Grok reads titles that already have a TMDB match, including stored genres, year, overview, and cast. It does not call TMDB, and it skips files that were never matched.</li>
  <li>The page shows its progress while it reads, then a short answer and title cards. A card opens the movie or the show. Play on a card uses the same players as the catalog. See Playback.</li>
  <li>A long result list can fold to one line. The newest list starts open. Opening or closing one by hand is kept.</li>
  <li>This turn and Chat show the estimated cost of the latest question and of the whole conversation. Try again appears after an error and repeats that question.</li>
</ul>
<p>Without an xAI key, Smart is hidden and the page asks you to add a key in Config.</p>
