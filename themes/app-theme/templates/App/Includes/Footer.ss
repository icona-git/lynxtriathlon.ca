<footer id="colophon" class="site-footer" role="contentinfo">
	<%-- The old theme's footer widget area, on every page: Recent Posts, Archives, Categories. Its Search
	     box is gone with the site search (2026-12-02). --%>
	<div class="footer-bg clearfix">
		<div class="widget-wrap">
			<div id="secondary" class="sidebar-container" role="complementary">
				<div class="widget-area" id="footer-widgets">
					<% cached 'footer-widgets', $FooterWidgetsCacheKey %>
					<% if $RecentPosts %>
					<aside id="recent-posts-2" class="widget widget_recent_entries">
						<h3 class="widget-title">Recent Posts</h3>
						<ul>
							<% loop $RecentPosts %><li><a href="$Link">$Title</a></li>
							<% end_loop %>
						</ul>
					</aside>
					<% end_if %>
					<% if $BlogArchiveMonths %>
					<aside id="archives-2" class="widget widget_archive">
						<h3 class="widget-title">Archives</h3>
						<ul>
							<% loop $BlogArchiveMonths %><li><a href="$Link">$Title</a></li>
							<% end_loop %>
						</ul>
					</aside>
					<% end_if %>
					<% if $BlogCategories %>
					<aside id="categories-2" class="widget widget_categories">
						<h3 class="widget-title">Categories</h3>
						<ul>
							<% loop $BlogCategories %><li class="cat-item"><a href="$Link">$Title</a></li>
							<% end_loop %>
						</ul>
					</aside>
					<% end_if %>
					<% end_cached %>
				</div>
			</div>
		</div>
	</div>
	<div class="site-info">
		<div class="copyright">Copyright &copy; $SiteConfig.Title</div>
		<div class="credit-info"></div>
	</div>
</footer>
