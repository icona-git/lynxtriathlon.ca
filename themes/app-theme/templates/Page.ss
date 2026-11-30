<!DOCTYPE html>
<html lang="$ContentLocale">
<head>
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
<div id="page" class="hfeed site">
<% include App\Includes\Header %>
$Layout
<% include App\Includes\Footer %>
</div>

<% if $HasPerm('CMS_ACCESS') %>$SilverStripeNavigator<% end_if %>
</body>
</html>
