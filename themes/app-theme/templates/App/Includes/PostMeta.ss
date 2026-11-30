<%-- A post's meta line: date, categories, tags, author. Dates print from $LocalPublishDate (the club's
     clock), never $PublishDate. --%>
<div class="entry-meta">
	<% if $LocalPublishDate %><span class="date"><a href="$Link" title="Permalink to $Title.ATT" rel="bookmark"><time class="entry-date" datetime="$LocalPublishDate.Format('y-MM-dd')">$LocalPublishDate.Format('MMMM d, y')</time></a></span><% end_if %>
	<% if $Categories %><span class="categories-links"><% loop $Categories %><a href="$Link" rel="category tag">$Title</a><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
	<% if $Tags %><span class="tags-links"><% loop $Tags %><a href="$Link" rel="tag">$Title</a><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
	<% if $Credits %><span class="author vcard"><% loop $Credits %><% if $URLSegment && not $Up.ProfilesDisabled %><a class="url fn n" href="$URL" title="View all posts by $Name.ATT" rel="author">$Name.XML</a><% else %><span class="fn n">$Name.XML</span><% end_if %><% if not $IsLast %>, <% end_if %><% end_loop %></span><% end_if %>
</div>
