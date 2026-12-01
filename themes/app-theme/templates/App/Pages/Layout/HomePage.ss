<%-- The banner slider (the old theme's imax_ibanner_slider, "max-19" overlay: text bottom left over a dark
     fade). js/src/imax-slider.js turns the .nx-slider blocks into the carousel; the data attributes are the
     settings the WordPress site ran with (full window height less 260px, parallax on), except the speed: 4 s per
     slide, where WordPress used 6 s (Dave, 2026-12-01: "a little quicker"). --%>
<% if $SliderSlides %>
<div class="ibanner nxs-max19 left">
	<div id="da-slider" class="da-slider" data-slider-speed="4000" data-slider-height="100" data-slider-reduct="260" data-slider-parallax="1">
		<% loop $SliderSlides %>
		<div class="nx-slider">
			<div class="da-img" style="background-image: url('{$SlideImage.URL}');"></div>
			<div class="slider-content-wrap"><div class="nx-slider-container">
				<% if $Title %><h2>$Title</h2><% end_if %>
				<% if $Text %><p>$Text</p><% end_if %>
				<% if $Link.exists %><a href="$Link.URL" class="da-link"<% if $Link.OpenInNew %> target="_blank" rel="noopener noreferrer"<% end_if %>>$Link.Title</a><% end_if %>
			</div></div>
		</div>
		<% end_loop %>
	</div>
</div>
<% end_if %>

<div id="main" class="site-main">
	<div id="primary" class="content-area nosidebar">
		<div id="content" class="site-content" role="main" tabindex="-1">
			<article class="page type-page hentry">
				<div class="entry-content">
					$Content
					$ElementalArea
				</div>
			</article>
		</div>
	</div>
</div>
