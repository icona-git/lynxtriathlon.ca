<% if $ErrorCode == 404 %>
<%-- The old theme's 404 page (i-max 404.php): the red bar with no heading in it (WordPress printed the bar with an
     empty title there), then "Not found" under the theme's large icon. The words are the theme's, verbatim, less
     "Maybe try a search?" and the search box: the site has no search (Dave, 2026-12-02). The page's own text in the
     CMS is not printed, as WordPress printed none, so the framework's "Error detail" line (dev mode only) never
     shows either. The vendored stylesheet already styles this markup (".error404 .page-title" and so on). --%>
<div class="iheader nx-titlebar">
	<div class="titlebar"></div>
</div>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
			<header class="page-header">
				<h1 class="page-title">Not found</h1>
			</header>

			<div class="page-wrapper">
				<div class="page-content">
					<h2>This is somewhat embarrassing, isn&rsquo;t it?</h2>
					<p>It looks like nothing was found at this location.</p>
				</div>
			</div>
		</div>
	</div>
</div>
<% else %>
<%-- Any other error page (500): the default page layout, as before. --%>
<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
			<article class="page type-page hentry">
				<div class="entry-content">
					$Content
				</div>
			</article>
		</div>
	</div>
</div>
<% end_if %>
