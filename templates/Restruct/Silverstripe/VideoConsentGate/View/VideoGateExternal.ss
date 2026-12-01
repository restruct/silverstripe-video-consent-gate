<%-- Link-out placeholder for a YouTube/Vimeo embed the lite players cannot show (View\VideoGate::renderExternal).
     A plain link (only for a provider host): nothing is requested from the provider unless the visitor follows it.
     data-vcg-css: when this markup is served from a cache, a gate script elsewhere on the page loads the stylesheet
     from it (see VideoGate.ss); no script tag here, so nothing in this placeholder loads anything by itself. --%>
<div class="vcg vcg--$Provider vcg--external" data-vcg-external<% if $FallbackStylesheetURL %> data-vcg-css="$FallbackStylesheetURL.ATT"<% end_if %><% if $RatioStyle %> style="$RatioStyle.ATT"<% end_if %>>
    <div class="vcg__placeholder">
        <% if $Title %><p class="vcg__title">$Title.XML</p><% end_if %>
        <% if $URL %>
        <a class="vcg__play" href="$URL.ATT" target="_blank" rel="noopener noreferrer">
            <span class="vcg__play-icon" aria-hidden="true"></span>
            <span class="vcg__play-text">$WatchLabel.XML</span>
            <span class="vcg__sr-only">($NewWindow.XML)</span>
        </a>
        <% end_if %>
        <p class="vcg__note">$Note.XML</p>
    </div>
</div>
