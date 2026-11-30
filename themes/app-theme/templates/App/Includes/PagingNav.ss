<%-- Page numbers under a list, in WordPress's paginate_links markup. Pass the paginated list as $List. --%>
<% if $List.MoreThanOnePage %>
<nav class="navigation paging-navigation" role="navigation" aria-label="Posts">
	<h2 class="screen-reader-text">Posts navigation</h2>
	<div class="nav-links">
		<div id="posts-nav" class="navigation">
			<ul class="page-numbers">
				<% if $List.NotFirstPage %><li><a class="prev page-numbers" href="$List.PrevLink"><span class="text">&laquo; Previous</span></a></li><% end_if %>
				<% loop $List.PaginationSummary(4) %>
				<% if $CurrentBool %><li><span aria-current="page" class="page-numbers current">$PageNum</span></li>
				<% else_if $Link %><li><a class="page-numbers" href="$Link">$PageNum</a></li>
				<% else %><li><span class="page-numbers dots">&hellip;</span></li>
				<% end_if %>
				<% end_loop %>
				<% if $List.NotLastPage %><li><a class="next page-numbers" href="$List.NextLink"><span class="text">Next &raquo;</span></a></li><% end_if %>
			</ul>
		</div>
	</div>
</nav>
<% end_if %>
