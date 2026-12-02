<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">

			<article class="post type-post status-publish format-standard hentry">
				<div class="meta-img">
				<% if $FeaturedImage.exists %>
					<div class="entry-thumbnail">
						<a href="$FeaturedImage.URL" title="$Title.ATT" class="tx-colorbox"><img src="$FeaturedImage.Fill(1200,480).URL" width="1200" height="480" alt="$FeaturedImage.AltFromTitle.ATT" class="attachment-imax-single-thumb size-imax-single-thumb wp-post-image"></a>
					</div>
				<% end_if %>
				</div>

				<div class="post-mainpart">
					<header class="entry-header">
						<% include App\Includes\PostMeta %>
					</header>

					<div class="entry-content">
						$Content
					</div>
				</div>
			</article>

			<% if $PreviousPost || $NextPost %>
			<nav class="navigation post-navigation" role="navigation" aria-label="Posts">
				<h2 class="screen-reader-text">Post navigation</h2>
				<div class="nav-links">
					<% if $PreviousPost %><a href="$PreviousPost.Link" rel="prev"><span class="meta-nav">&larr;</span> $PreviousPost.Title</a><% end_if %>
					<% if $NextPost %><a href="$NextPost.Link" rel="next">$NextPost.Title <span class="meta-nav">&rarr;</span></a><% end_if %>
				</div>
			</nav>
			<% end_if %>

		</div>
	</div>
</div>
