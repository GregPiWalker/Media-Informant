<p class="help-kicker">Help</p>
<h1>Commands</h1>
<p>The three-line button on a detail page opens that item’s commands. The list depends on the kind of page. A command that needs the file waits when the source drive is unplugged. If the source is present and the file is gone, the page says the command could not run.</p>
<nav class="help-onpage" aria-label="On this page">
  <a href="#cmd-file">A movie or episode</a>
  <a href="#cmd-disc">A physical disc</a>
  <a href="#cmd-group">A show or a parts group</a>
  <a href="#cmd-folder">A movie folder</a>
  <a href="#cmd-press">Press and hold</a>
</nav>

<h2 id="cmd-file">A movie or episode</h2>
<p>A file page, including a digital movie, a documentary, and a TV episode, can offer:</p>
<ul>
  <li><strong>Match title</strong> or <strong>Change match</strong> opens a search for this file. The label is Change match once a match is saved. The search uses TMDB, or RiffTrax or MST3K when that movie folder’s scan service says so.</li>
  <li><strong>Edit Data</strong> changes the title, year, overview, poster, genres, primary genre, and notes. On a TV episode the title is the show name for this file, and Episode title is separate. Leave Episode title blank to use the name from the filename. Leave the poster file empty to keep the current image. Remove the current poster takes the image off this title.</li>
  <li><strong>Clear Match</strong> is available once a lookup has been saved or has failed. It drops the match so the file can be looked up again, and puts the year back to a year in the filename.</li>
  <li><strong>Treat as Series</strong> groups a movie or documentary with other files of the same title. <strong>Treat Individually</strong> lists that file on its own again. A TV episode does not offer these two commands.</li>
  <li><strong>Treat Folder as TV Show</strong> or <strong>Treat Folder as Movies</strong> appears when the file sits in a library folder. It sets that whole folder, then returns to the catalog. The opposite command is shown for the type the folder has now.</li>
  <li><strong>Exclude Parent Dir</strong> adds the file’s parent folder to the excluded paths and removes those files from the catalog.</li>
  <li><strong>Hide</strong> keeps the match and omits the file from the catalog until Show hidden files is on in Config. <strong>Unhide</strong> is shown instead while the file is hidden.</li>
</ul>

<h2 id="cmd-disc">A physical disc</h2>
<p>A disc added with the camera has a shorter menu. There is no file to match, play, or share.</p>
<ul>
  <li><strong>Edit Data</strong> changes the title, year, overview, poster, genres, and notes.</li>
  <li><strong>Hide</strong> and <strong>Unhide</strong> work the same way as on a file.</li>
  <li><strong>Remove</strong> asks you to confirm, then deletes that disc from the catalog. It does not delete a file on a share. This is separate from Trash on the Tools page.</li>
</ul>

<h2 id="cmd-group">A show or a parts group</h2>
<p>A TV show, and a movie or episode that is split into parts, uses the group page.</p>
<ul>
  <li><strong>Edit Data</strong> changes the title, year, overview, poster, and genres. On a show, the title applies to the whole series. On a parts group, the title is the shared episode or movie name. The poster and the primary genre are saved on every file in the group.</li>
  <li><strong>Re-scan</strong> runs the video scan on the files in this group. The same checkboxes as a full scan decide which files are included. See Scan.</li>
  <li><strong>Clear Matches</strong> drops the saved matches on those files and leaves them unidentified. It is shown when a file in the group has already been looked up.</li>
</ul>

<h2 id="cmd-folder">A movie folder</h2>
<p>A top-level movie folder, such as a RiffTrax folder or any other folder of movies, has no Edit Data.</p>
<ul>
  <li><strong>Re-scan</strong> looks up the movies in that folder. The folder’s scan service decides whether that is TMDB, RiffTrax, or MST3K.</li>
  <li><strong>Configure Scan</strong> saves that service for the folder. Later re-scans and Match title use it. TV shows do not have this command.</li>
  <li><strong>Clear Matches</strong> drops saved matches in the folder and does not change the scan service. Use it before a new service should replace titles that are already matched, then scan with Unidentified turned on.</li>
</ul>

<h2 id="cmd-press">Press and hold</h2>
<p>Two commands sit on the file page and are not in the three-line menu.</p>
<ul>
  <li><strong>Set as primary genre</strong> is a long press or a right-click on a genre chip that is not already primary. The primary chip has no menu. Chips shown only because the page borrowed genres from TMDB have no menu either. A show page sets the primary genre from Edit Data.</li>
  <li><strong>Copy file-share path</strong> is a long press or a right-click on the file path at the bottom of the page. It copies that source’s SMB path plus the folder and file. A long press copies the full file path. A desktop right-click copies the parent folder in a form Finder’s Go to Folder accepts, with spaces percent-encoded and a trailing slash. When that source has no SMB path, a short message appears and the copy fails. Both outcomes are written to the log. A physical disc prints “physical disc” and has no copy command.</li>
</ul>
