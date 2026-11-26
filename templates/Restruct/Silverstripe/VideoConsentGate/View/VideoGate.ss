<%-- Consent gate for one YouTube/Vimeo video (View\VideoGate). Before consent only the placeholder shows; the
     lite element is hidden and inert until the gate script imports its library. Nothing here makes the browser
     contact YouTube or Vimeo: the poster comes from this site's poster endpoint. Keep the data-vcg* hooks, the
     gate script relies on them. --%>
<div class="vcg vcg--$Provider<% if $PosterURL %> vcg--poster<% end_if %>" data-vcg data-vcg-adapter="$Adapter.ATT"<% if $AdapterCategory %> data-vcg-category="$AdapterCategory.ATT"<% end_if %><% if $AdapterURL %> data-vcg-adapter-url="$AdapterURL.ATT"<% end_if %><% if $RatioStyle %> style="$RatioStyle.ATT"<% end_if %>>
    <div class="vcg__placeholder" data-vcg-placeholder>
        <% if $PosterURL %><img class="vcg__poster" src="$PosterURL.ATT" alt="" loading="lazy" decoding="async"><% end_if %>
        <% if $Title && not $PosterURL %><p class="vcg__title">$Title.XML</p><% end_if %>
        <button type="button" class="vcg__play" data-vcg-play aria-label="$PlayLabel.ATT<% if $Title %>: $Title.ATT<% end_if %>">
            <span class="vcg__play-icon" aria-hidden="true"></span>
            <span class="vcg__play-text">$PlayLabel.XML</span>
        </button>
        <p class="vcg__note">$Note.XML</p>
    </div>
    <% if $IsVimeo %>
    <lite-vimeo hidden videoid="$VideoID.ATT"<% if $VideoHash %> videohash="$VideoHash.ATT"<% end_if %><% if $Start %> start="{$Start.ATT}s"<% end_if %><% if $Title %> videotitle="$Title.ATT"<% end_if %> videoplay="$PlayShort.ATT"></lite-vimeo>
    <% else %>
    <lite-youtube hidden<% if $PlaylistID %> playlistid="$PlaylistID.ATT"<% else %> videoid="$VideoID.ATT"<% end_if %><% if $Start %> videostartat="$Start.ATT"<% end_if %><% if $Title %> videotitle="$Title.ATT"<% end_if %> videoplay="$PlayShort.ATT" posterquality="$PosterQuality.ATT" nocookie disablenoscript params="$YouTubeParams.ATT"></lite-youtube>
    <% end_if %>
</div>
