<!DOCTYPE html>
<html lang="$ContentLocale">
<head>
<%-- Google Tag Manager: the container the WordPress site loaded through GTM4WP. The Header and Footer
     plugin's gtag.js for UA-143247872-1 is not carried over: Universal Analytics stopped collecting in 2023. --%>
<!-- Google Tag Manager -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','GTM-NMRHCD3');</script>
<!-- End Google Tag Manager -->
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>$SEOPageTitle</title>
    $MetaTags(false)
    <%-- Favicon --%>
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/png" sizes="192x192" href="/icon-192.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <%-- Schema markup if present --%>
    <% if $SchemaJson %><script type="application/ld+json">$SchemaJson</script><% end_if %>
</head>
<%-- The page shell is the old WordPress theme's (i-max): #page holds the utility bar, the header, the
     slider or title bar, #main and the footer, and the vendored stylesheet keys on the body classes. --%>
<body class="$BodyClasses">
<!-- Google Tag Manager (noscript) -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-NMRHCD3"
height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->
<div id="page" class="hfeed site">
<% include App\Includes\Header %>
$Layout
<% include App\Includes\Footer %>
</div>

<% if $HasPerm('CMS_ACCESS') %>$SilverStripeNavigator<% end_if %>
</body>
</html>
