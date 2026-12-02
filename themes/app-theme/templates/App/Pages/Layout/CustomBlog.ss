<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
		<% if $PaginatedList.Exists %>
			<div class="blog-columns" id="blog-cols">
				<% loop $PaginatedList %>
				<% if $Top.IsArchiveView %><% include App\Includes\PostListItem SummaryClass='entry-summary' %><% else %><% include App\Includes\PostListItem SummaryClass='entry-content' %><% end_if %>
				<% end_loop %>
			</div>
			<% include App\Includes\PagingNav List=$PaginatedList %>
		<% else %>
			<header class="page-header">
				<h2 class="page-title">Nothing Found</h2>
			</header>
			<%-- The old theme's text, less its "Perhaps searching can help." and search box: the site has no
			     search (2026-12-02). --%>
			<div class="page-content">
				<p>It seems we can&rsquo;t find what you&rsquo;re looking for.</p>
			</div>
		<% end_if %>
		</div>
	</div>
</div>
