<%-- Utility bar: the social icons from Settings (SEO > Social, and YouTube). The old theme showed the bar
     only when it had something to show. --%>
<% if $SocialLinks %>
<div id="utilitybar" class="utilitybar colored-bg">
	<div class="ubarinnerwrap">
		<div class="socialicons">
			<ul class="social"><% loop $SocialLinks %><li><a href="$URL" title="$Slug" target="_blank" rel="noopener"><i class="genericon socico genericon-$Slug" aria-hidden="true"></i><span class="screen-reader-text">$Name</span></a></li><% end_loop %></ul>
		</div>
	</div>
</div>
<% end_if %>

<div class="headerwrap">
	<header id="masthead" class="site-header" role="banner">
		<div class="headerinnerwrap">
			<%-- The WordPress site had no logo image: the header is the site title and tagline as text
			     (Settings > Main). The title is the page's h1 only on the home page, which has no title bar. --%>
			<span id="site-titlendesc">
				<a class="home-link" href="$BaseURL" title="$SiteConfig.Title.ATT" rel="home">
					<% if $ClassName.ShortName == 'HomePage' %><h1 class="site-title">$SiteConfig.Title</h1><% else %><span class="site-title">$SiteConfig.Title</span><% end_if %>
					<% if $SiteConfig.Tagline %><span class="site-description">$SiteConfig.Tagline</span><% end_if %>
				</a>
			</span>

			<div id="navbar" class="navbar colored-drop">
				<nav id="site-navigation" class="navigation main-navigation" role="navigation" aria-label="Main">
					<h3 class="menu-toggle" role="button" tabindex="0" aria-expanded="false" aria-controls="sidr-left">Menu</h3>
					<a class="screen-reader-text skip-link" href="#content" title="Skip to content">Skip to content</a>
					<%-- The page tree, in page order: top-level pages ticked "Show in Main Menu", each with its
					     child pages. Classes are WordPress's page-list classes, which the stylesheet expects. --%>
					<div class="nav-container"><ul>
						<% loop $MainMenu %>
						<li class="page_item<% if $Children %> page_item_has_children<% end_if %><% if $LinkingMode == 'current' %> current_page_item<% else_if $LinkingMode == 'section' %> current_page_ancestor<% end_if %>"><a href="$Link"<% if $LinkingMode == 'current' %> aria-current="page"<% end_if %>>$MenuTitle.XML</a><% if $Children %>
							<ul class="children">
								<% loop $Children %><li class="page_item<% if $LinkingMode == 'current' %> current_page_item<% end_if %>"><a href="$Link"<% if $LinkingMode == 'current' %> aria-current="page"<% end_if %>>$MenuTitle.XML</a></li>
								<% end_loop %>
							</ul><% end_if %>
						</li>
						<% end_loop %>
					</ul></div>
				</nav>
				<%-- No search box: the site has no search (2026-12-02). The body class nx-no-search
				     (Page::BodyClasses()) sets the menu flush right, as the old theme did without the box. --%>
			</div>
			<div class="clear"></div>
		</div>
	</header>
</div>
