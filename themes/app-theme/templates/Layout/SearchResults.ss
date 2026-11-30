<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
		<% if $Results.Exists %>
			<div class="blog-columns">
				<% loop $Results %>
				<% if $ClassName.ShortName == 'CustomBlogPost' %>
				<% include App\Includes\PostListItem SummaryClass='entry-summary' %>
				<% else %>
				<article class="page type-page hentry">
					<div class="post-mainpart">
						<header class="entry-header">
							<h2 class="entry-title"><a href="$Link" rel="bookmark">$Title</a></h2>
						</header>
						<div class="entry-summary">
							<p>$Content.Summary(32)</p>
						</div>
					</div>
				</article>
				<% end_if %>
				<% end_loop %>
			</div>
			<% include App\Includes\PagingNav List=$Results %>
		<% else %>
			<header class="page-header">
				<h2 class="page-title">Nothing Found</h2>
			</header>
			<div class="page-content">
				<p>Sorry, but nothing matched your search terms. Please try again with different keywords.</p>
				<% include App\Includes\SearchForm %>
			</div>
		<% end_if %>
		</div>
	</div>
</div>
