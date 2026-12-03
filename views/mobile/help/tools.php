<p class="help-kicker">Help</p>
<h1>Tools</h1>
<p>Tools is the wrench in the header. It browses the files in a source folder. The commands below exist only on this page. Renames and Trash change files on disk. The catalog is updated to match.</p>
<nav class="help-onpage" aria-label="On this page">
  <a href="#tools-source">Source directory</a>
  <a href="#tools-rename">Rename Group</a>
  <a href="#tools-smart">Smart Rename</a>
  <a href="#tools-trash">Trash</a>
</nav>

<h2 id="tools-source">Source directory</h2>
<p>Pick a video or music folder saved in Config. A source that also has an SMB path shows that share after the folder path. An absent source is marked absent and cannot be opened. The tree lists folders and files under the one you picked. A short tap opens a folder.</p>
<p>The commands are on a press-and-hold or a right-click. Which ones appear depends on the row:</p>
<ul>
  <li>A folder of media files offers <strong>Rename Group</strong>.</li>
  <li>A folder that contains only other folders offers <strong>Smart Rename</strong>.</li>
  <li>A file offers <strong>Trash</strong>.</li>
</ul>
<p>A row that fits none of those, such as an empty folder, does not open the menu.</p>

<h2 id="tools-rename">Rename Group</h2>
<p>Rename Group changes filenames in the one folder you opened. It leaves the folders inside that folder alone. The dialog has three fields, and the button under them starts as <strong>Rename</strong>.</p>
<ul>
  <li><strong>Find in filenames</strong> is the text to replace. The box starts with the characters those filenames share at the beginning. Clear or edit it when a shorter piece should change.</li>
  <li><strong>Replacement</strong> is the text to put in that spot. Leave it empty to delete the found text and keep the rest of each name.</li>
  <li><strong>File types</strong> limits the change to the extensions you leave checked, such as mkv. Each type in the folder starts checked.</li>
</ul>
<p><strong>Rename</strong> is the preview. It lists every matching file as its current name, then an arrow, then the name it would have. The files stay on disk, and the catalog stays as it is. The line under the list says how many renames are waiting.</p>
<ul>
  <li>A name that would replace a file already in the folder is listed as already existing and is left out of the count.</li>
  <li>A name the folder cannot use is listed as invalid and is left out of the count.</li>
  <li>When nothing in the checked types contains the find text, the dialog says so.</li>
  <li>When the list has at least one rename, the button changes to <strong>Apply</strong>.</li>
</ul>
<p><strong>Apply</strong> renames those files and stores the new names in the catalog. The list updates to the result: how many were renamed, how many catalog rows changed, and any that were skipped or failed. The folder listing reloads behind the dialog. When that finishes without an error, the button goes away and the list grows into the space it left, so the result stays on screen. An error leaves Apply in place.</p>
<p>Editing the find text, the replacement, or a file type clears the list and returns the button to Rename. The next preview uses the fields as they are now.</p>

<h2 id="tools-smart">Smart Rename</h2>
<p>Smart Rename is for a folder of episode folders whose filenames carry extra show and season text. It needs an xAI key in Config. Grok proposes one phrase to remove from each episode folder so the episode number and title remain. The extension stays.</p>
<p>The plan lists the proposed names before anything is renamed. Cancel leaves the files alone. Rename applies the phrases you were shown. A folder with no episode video files reports that nothing was found.</p>

<h2 id="tools-trash">Trash</h2>
<p>Trash moves one file into a <strong>#recycle</strong> folder at that file’s directory or somewhere above it, including above the source. The name must be exactly #recycle. The browser asks you to confirm first. Cancel does nothing.</p>
<p>The file keeps its folders inside that recycle bin. An existing file at the destination is left alone, and the original stays. If no #recycle folder is found, the file stays and the page says so. After a move, that file drops out of the catalog and the folder listing reloads.</p>
<p>Trash is not Remove on a physical disc. Remove only drops a disc from the catalog. See Commands.</p>
