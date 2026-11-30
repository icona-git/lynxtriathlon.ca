<% include App\Includes\TitleBar %>

<div id="main" class="site-main">
	<div id="primary" class="content-area">
		<div id="content" class="site-content" role="main" tabindex="-1">
			<article class="page type-page hentry">
				<%-- ContactPage extends UserDefinedForm: $Form is the userforms form built in the CMS (Form
				     Fields tab). After a submission userforms blanks $Form and puts the confirmation message
				     in $Content. --%>
				<div class="entry-content">
					$Content
					$Form
					$ElementalArea
				</div>
			</article>
		</div>
	</div>
</div>
