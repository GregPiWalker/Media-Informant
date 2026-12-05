<p class="help-kicker">Help</p>
<h1>Playback</h1>
<p>A title can play on a Kodi player you configure, and in VLC on an iPhone or iPad. Physical discs stay in the catalog and have no play button. Add players on the General tab in Config.</p>
<nav class="help-onpage" aria-label="On this page">
  <a href="#play-where">Where Play appears</a>
  <a href="#play-kodi">Play on Kodi</a>
  <a href="#play-vlc">Play in VLC</a>
  <a href="#play-default">Which button a tap uses</a>
  <a href="#play-watched">Last watched</a>
</nav>

<h2 id="play-where">Where Play appears</h2>
<p>The title page shows every play button that this device can use. A list row, a Continue watching card, a poster sheet, and a Smart Search result use one compact Play control.</p>
<ul>
  <li>A tap on that compact control uses the default play action from Config.</li>
  <li>A long press or a right-click on the same control lists every available choice.</li>
  <li>With two or more Kodi players saved, the header has a player button. The choice is kept for later plays. The button label uses that player’s name, such as Play on Living Room.</li>
</ul>

<h2 id="play-kodi">Play on Kodi</h2>
<p>Leave every Kodi row blank and Play on Kodi stays hidden. Each row is one player. Name is the label you pick. Host is an IP address or hostname, without http://. Port defaults to 8080. Username and password are optional and are sent only to that player.</p>
<p>Kodi is asked to open the file through the SMB path saved on that video or music source. A source with no SMB path uses the Path prefix in Config. Leave the prefix empty as well and the request uses smb:// plus this site’s host and the NAS path.</p>
<p>Signal a Kodi Launcher to bring Kodi forward is off until you turn it on. When it is on, Play asks Kodi to start the file immediately, then signals the launcher on the selected player whether or not that request started playback. Kodi can start the file while another app is still in front. The launcher brings that Kodi window forward, and Play is finished. If the first request fails or times out, Play waits and asks Kodi again. You see a failure only when that second request also fails. Match Launcher listening port and Launcher path to the launcher on that device. The launcher should bring the current Kodi window forward. The wait is 0 to 15 seconds and defaults to 5, and it runs only before the second attempt. A play that already started does not wait. A failed signal is written to the log. When the first request failed, the second attempt still runs. With the switch off, Play talks only to Kodi, and the launcher fields are ignored.</p>

<h2 id="play-vlc">Play in VLC</h2>
<p>Play in VLC is offered on an iPhone or iPad. It opens the file in VLC. The NAS serves that file for a short time so VLC can read it. Other devices keep Kodi when a player is configured.</p>

<h2 id="play-default">Which button a tap uses</h2>
<p>Default play action in Config has three choices. The title page still shows every available button.</p>
<ul>
  <li><strong>Automatic</strong> plays on Kodi when a player is configured, and in VLC on an iPhone or iPad otherwise.</li>
  <li><strong>Prefer Kodi</strong> does the same, and uses VLC on those devices only when no player is configured.</li>
  <li><strong>Prefer VLC on iPhone and iPad</strong> uses VLC on those devices when the file can be opened, and Kodi otherwise.</li>
</ul>

<h2 id="play-watched">Last watched</h2>
<p>A play that starts marks that file as watched. Continue watching, on the List and Poster views, shows the latest of those titles, up to 18. A series card names the episode under the show title. The card opens that file, and its Play control plays that file.</p>
<p>The title page can clear last watched. In Poster view, the sheet’s Mark watched button records a title, and Mark unwatched clears it. A long press or a right-click on the poster card does the same. Clearing a title drops it from Continue watching. The List view can also show a Last watched column. See List View and Poster View.</p>
