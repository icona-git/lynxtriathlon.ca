<%-- One post in a list (the old theme's content.php). $SummaryClass is "entry-summary" on archive and
     search lists and "entry-content" on the blog index, as it was. --%>
<article class="post type-post status-publish format-standard hentry">
	<div class="meta-img">
	<% if $FeaturedImage.exists %>
		<div class="entry-thumbnail">
			<div class="dateonimg">
				<span class="pdate">$LocalPublishDate.Format('dd')</span><span class="pmonth">$LocalPublishDate.Format('MMM')/$LocalPublishDate.Format('yy')</span>
			</div>
			<img src="$FeaturedImage.Fill(604,270).URL" width="604" height="270" alt="$FeaturedImage.AltFromTitle.ATT" class="attachment-post-thumbnail size-post-thumbnail wp-post-image" loading="lazy">
		</div>
	<% else %>
		<div class="entry-nothumb">
			<div class="noimg-bg"></div>
			<div class="dateonimg">
				<span class="pdate">$LocalPublishDate.Format('dd')</span><span class="pmonth">$LocalPublishDate.Format('MMM')/$LocalPublishDate.Format('yy')</span>
			</div>
		</div>
	<% end_if %>
	</div>

	<div class="post-mainpart">
		<header class="entry-header">
			<h2 class="entry-title"><a href="$Link" rel="bookmark">$Title</a></h2>
			<% include App\Includes\PostMeta %>
		</header>

		<div class="<% if $SummaryClass %>$SummaryClass<% else %>entry-content<% end_if %>">
			<% if $Summary %>$Summary<% else %><p>$ExcerptWords<% if $ExcerptTruncated %><a class="moretag" href="$Link">Read More...</a><% end_if %></p><% end_if %>
		</div>

		<footer class="entry-meta"></footer>
	</div>
</article>
