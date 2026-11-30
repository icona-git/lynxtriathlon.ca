<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
			<article class="page type-page hentry">
				<div class="entry-content">
					$Content

					<%-- The schedule, laid out as the WordPress page was typed: a year heading, a red month
					     heading, one paragraph per race, a rule after each month. Past races are not in
					     $RaceSchedule. $ClosingContent is the sentence the old page ended with. --%>
					<% loop $RaceSchedule %>
					<h2 class="race-year">$Year Race Schedule</h2>
					<% loop $Months %>
					<h3 class="race-month">$Month</h3>
					<% loop $Races %>
					<p class="race"><strong>$Title</strong><% if $DateLine %><br>
					<strong>Date:</strong> $DateLine<% end_if %><% if $RaceType %><br>
					<strong>Type:</strong> $RaceType<% end_if %><% if $Details %><br>
					<strong>$DetailsLabelOrDefault:</strong> $Details<% end_if %><% if $Location %><br>
					<strong>Location:</strong> $Location<% end_if %><% if $Organizer %><br>
					<strong>Organizer:</strong> $Organizer<% end_if %><% if $SafeLinkURL %><br>
					<em><a href="$SafeLinkURL">$LinkTextOrDefault</a></em><% end_if %></p>
					<% end_loop %>
					<hr>
					<% end_loop %>
					<% end_loop %>

					$ClosingContent

					$ElementalArea
				</div>
			</article>
		</div>
	</div>
</div>
