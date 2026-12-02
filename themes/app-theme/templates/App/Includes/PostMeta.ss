<%-- A post's meta line: date, categories, tags, author. Dates print from $LocalPublishDate (the club's
     clock), never $PublishDate. Categories and tags print by name, as WordPress listed them; unsorted, MariaDB
     returns them in a different order from one request to the next. The Title columns are utf8mb4_unicode_ci,
     so the order ignores case, like WordPress's. --%>
<div class="entry-meta">
	<% if $LocalPublishDate %><span class="date"><a href="$Link" title="Permalink to $Title.ATT" rel="bookmark"><time class="entry-date" datetime="$LocalPublishDate.Format('y-MM-dd')">$LocalPublishDate.Format('MMMM d, y')</time></a></span><% end_if %>
	<% if $Categories %><span class="categories-links"><% loop $Categories.Sort('Title') %><a href="$Link" rel="category tag">$Title</a><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
	<% if $Tags %><span class="tags-links"><% loop $Tags.Sort('Title') %><a href="$Link" rel="tag">$Title</a><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
	<% if $Credits %><span class="author vcard"><% loop $Credits %><% if $URLSegment && not $Up.ProfilesDisabled %><a class="url fn n" href="$URL" title="View all posts by $Name.ATT" rel="author">$Name.XML</a><% else %><span class="fn n">$Name.XML</span><% end_if %><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
</div>
