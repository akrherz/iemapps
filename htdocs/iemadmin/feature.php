<?php
require_once "../../include/facebook_text.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['facebook_preview'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_POST['preview_story'], $_POST['preview_at']) ||
        !is_string($_POST['preview_story']) || !is_string($_POST['preview_at'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid preview request.']);
        exit;
    }
    try {
        $previewAt = new DateTime($_POST['preview_at'], new DateTimeZone("America/Chicago"));
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid publication time.']);
        exit;
    }
    try {
        echo json_encode([
            'text' => facebook_story_text($_POST['preview_story'], feature_permalink($previewAt)),
        ], JSON_THROW_ON_ERROR);
    } catch (RuntimeException | JsonException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Could not generate the Facebook preview.']);
    }
    exit;
}

// Need session to track state
session_start();

require_once "/opt/iem/config/settings.inc.php";
require_once "/opt/iem/include/database.inc.php";
require_once "/opt/iem/include/forms.php";
require_once "../../include/myview.php";
require_once "../../include/facebook_graph.php";

$msgs = array();

define("TOKEN_NAME", "iem_facebook_access_token");
$mesosite = iemdb("mesosite");
$st_titlecheck = iem_pg_prepare(
    $mesosite,
    "select valid from feature where title = $1",
);
$st_selector = iem_pg_prepare($mesosite, "select valid from feature WHERE " .
    "date(valid) = $1");
$st_deletor = iem_pg_prepare($mesosite, "DELETE from feature WHERE " .
    "date(valid) = $1");
$st_injector = iem_pg_prepare($mesosite, "INSERT into feature " .
    "(valid, title, story, caption, voting, tags, fbid, appurl, " .
    "javascripturl, mediasuffix, media_height, media_width) VALUES " .
    "($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12)");
$st_updator = iem_pg_prepare($mesosite, "UPDATE feature SET fbid = $1 WHERE " .
    "date(valid) = $2");
$st_get_at = iem_pg_prepare($mesosite, "SELECT propvalue from properties WHERE " .
    "propname = $1");
$st_insert_at = iem_pg_prepare($mesosite, "INSERT into properties(propname, " .
    "propvalue) VALUES ($1, $2)");
$st_update_at = iem_pg_prepare($mesosite, "UPDATE properties SET propvalue = $1 " .
    "WHERE propname = $2");

global $fb_feature_secret;
$appId = '148705700931';
$callback = 'https://iemapps.agron.iastate.edu/iemadmin/feature.php';

// Do we have a token in the database?
$rs = pg_execute($mesosite, $st_get_at, array(TOKEN_NAME));
if (pg_num_rows($rs) == 0) {
    $accessToken = null;
} else {
    $accessToken = pg_fetch_result($rs, 0, 0);
    $msgs[] = "Found access_token within the database.";
}

// If we got a response with a token to save, save it
try {
    if (isset($_GET['code']) || isset($_GET['error'])) {
        facebook_validate_state($_GET['state'] ?? null);
        if (isset($_GET['error'])) {
            throw new RuntimeException('Facebook login was declined or failed.');
        }
        if (!is_string($_GET['code']) || $_GET['code'] === '') {
            throw new RuntimeException('Facebook login did not return an authorization code.');
        }
        $res = facebook_graph_request('GET', '/oauth/access_token', [
            'client_id' => $appId,
            'client_secret' => $fb_feature_secret,
            'redirect_uri' => $callback,
            'code' => $_GET['code'],
        ]);
        if (empty($res['access_token']) || !is_string($res['access_token'])) {
            throw new RuntimeException('Facebook did not return an access token.');
        }
        $saved = pg_num_rows($rs) === 0
            ? pg_execute($mesosite, $st_insert_at, array(TOKEN_NAME, $res['access_token']))
            : pg_execute($mesosite, $st_update_at, array($res['access_token'], TOKEN_NAME));
        if ($saved === false) {
            throw new RuntimeException('Could not save the Facebook access token.');
        }
        $accessToken = $res['access_token'];
        $msgs[] = "Saved access_token to database.";
    }
} catch (RuntimeException $e) {
    $msgs[] = "Error: " . $e->getMessage();
}
$loginUrl = facebook_login_url($appId, $callback);

$javascripturl = isset($_REQUEST["javascripturl"]) ? $_REQUEST["javascripturl"] : null;
$appurl = isset($_REQUEST["appurl"]) ? $_REQUEST["appurl"] : null;
$story = isset($_REQUEST["story"]) ? $_REQUEST["story"] : null;
$title = isset($_REQUEST["title"]) ? $_REQUEST["title"] : null;
$caption = isset($_REQUEST["caption"]) ? $_REQUEST["caption"] : null;
$tags = isset($_REQUEST["tags"]) ? $_REQUEST["tags"] : null;
$facebookTextEdited = isset($_POST['facebook_text_override']) &&
    $_POST['facebook_text_override'] === 'yes';
if ($facebookTextEdited && (!isset($_POST['facebook_text']) || !is_string($_POST['facebook_text']))) {
    http_response_code(400);
    exit('Invalid Facebook text.');
}
$voting = (isset($_REQUEST["voting"]) && $_REQUEST["voting"] == "yes") ? 't' : 'f';
$mediasuffix = isset($_REQUEST["mediasuffix"]) ? $_REQUEST["mediasuffix"] : "png";
$media_height = get_int404("media_height", null);
$media_width = get_int404("media_width", null);

// Want appurl inserted as null if empty
if (empty($appurl)) $appurl = null;

$app = "";

if ($accessToken) {
    try {
        $response = facebook_graph_request('GET', '/me', ['fields' => 'name'], $accessToken, $fb_feature_secret);
        if (empty($response['name']) || !is_string($response['name'])) {
            throw new RuntimeException('Facebook did not return a user name.');
        }
        $app .= "Hello, " . htmlspecialchars($response['name'], ENT_QUOTES, 'UTF-8') . ". ";
    } catch (RuntimeException $e) {
        $msgs[] = "Error: " . $e->getMessage();
    }
}
$app .= '<a href="' . htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') .
    '">' . ($accessToken ? 'Reconnect Facebook' : 'Login') . '</a>';

if (!is_null($story) && !is_null($title)) {
    $at_str = isset($_REQUEST["at_on"]) ? $_REQUEST["at"] : "";
    $publish_at = new DateTime($at_str, new DateTimeZone("America/Chicago"));

    // Abort if we already have an entry, too painful.
    $res = pg_execute($mesosite, $st_selector, array($publish_at->format('Y-m-d')));
    if (pg_num_rows($res) !== 0){
        die("Database entry already exists!");
    }

    // Preflight check the title
    $res = pg_execute($mesosite, $st_titlecheck, array($title));
    if (pg_num_rows($res) !== 0){
        die("Abort as title is not unique!");
    }

    $permalink = feature_permalink($publish_at);
    $postToFacebook = isset($_REQUEST["facebook"]) && $_REQUEST["facebook"] == "yes";
    if ($postToFacebook) {
        try {
            $facebookMessage = $facebookTextEdited
                ? $_POST['facebook_text'] : facebook_story_text($story, $permalink);
        } catch (RuntimeException $e) {
            http_response_code(500);
            exit('Could not generate the Facebook text: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }
    $thumbnail = sprintf(
        "https://mesonet.agron.iastate.edu/onsite/features/%s.%s",
        $publish_at->format("Y/m/ymd"),
        $mediasuffix
    );
    // Here's the rub, Facebook wants to visit the permalink above to scrape content
    // So we need to get this info into the database before we tell facebook about it
    pg_execute($mesosite, $st_deletor, array($publish_at->format('Y-m-d')));
    pg_execute(
        $mesosite,
        $st_injector,
        array(
            $publish_at->format("Y-m-d H:i:s"), $title, $story, $caption,
            $voting, $tags, null, $appurl, $javascripturl,
            $mediasuffix, $media_height, $media_width
        ),
    );

    if ($postToFacebook) {
        $data = facebook_post_data(
            $permalink,
            $facebookMessage,
            $at_str != "" ? $publish_at->getTimestamp() : null,
            $appurl
        );
        if ($at_str != "" && !is_null($appurl)) {
            $msgs[] = "Facebook scheduled posts cannot include an app action link.";
        }
        $story_fbid = null;
        $postSubmitted = false;
        try {
            // Get a page access token to use
            if (!$accessToken) {
                throw new RuntimeException('Log in to Facebook before publishing.');
            }
            $response = facebook_graph_request(
                'GET', '/157789644737', ['fields' => 'access_token'], $accessToken, $fb_feature_secret
            );
            if (empty($response['access_token']) || !is_string($response['access_token'])) {
                throw new RuntimeException('Facebook did not return a Page access token.');
            }
            $postSubmitted = true;
            $response = facebook_graph_request(
                'POST', '/157789644737/feed', $data, $response['access_token'], $fb_feature_secret
            );
            if (!isset($response['id']) || !is_string($response['id']) ||
                !preg_match('/^(?:157789644737_)?([0-9]+)$/', $response['id'], $matches)) {
                throw new RuntimeException('Facebook accepted the post but returned an unexpected post ID; check the Page before retrying.');
            }
            $story_fbid = $matches[1];
        } catch (RuntimeException $e) {
            $msgs[] = "Error: " . $e->getMessage();
            if ($postSubmitted) {
                $msgs[] = "Check the Facebook Page before retrying; the post may have been created.";
            }
        }
        if ($story_fbid) {
            $msgs[] = sprintf(
                "Facebook <a href=\"https://www.facebook.com/" .
                    "permalink.php?story_fbid=%s&id=157789644737\">post created</a>.",
                $story_fbid
            );

            pg_execute($mesosite, $st_updator, array($story_fbid, $publish_at->format('Y-m-d')));
        }
    }
}

$t = new MyView();
$t->jsextra = '<script src="feature.js"></script>';

// Default timestamp is 5:30 AM tomorrow
$dt = new DateTime();
$dt->setTime(5, 30);
$dt->modify('+1 day');
$at = $dt->format('Y-m-d\\TH:i:s');

$logmsgs = "<ul>";
foreach ($msgs as $msg) {
    if (strncmp($msg, 'Error: ', 7) === 0) {
        $msg = htmlspecialchars($msg, ENT_QUOTES, 'UTF-8');
    }
    $logmsgs .= sprintf("<li>%s</li>", $msg);
}

$logmsgs .= "</ul>";

$t->content = <<<EOF

{$app}

<ul class="breadcrumb">
<li><a href="/iemadmin/">Admin Mainpage</a></li>
</ul>

{$logmsgs}

<h3>IEM Feature Publisher</h3>
<form method="POST" action="feature.php">

<p>Feature Title:
<br /><input type="text" name="title" size="80" /></p>

<p>Enter Story:
<br /><textarea id="story" name="story" rows="20" cols="70"></textarea></p>

<p>Caption:
<br /><input type="text" name="caption" size="80" /></p>

<p>Tags:
<br /><input type="text" name="tags" size="80" /></p>

<p>AppURL:
<br /><input type="text" name="appurl" size="80" /></p>

<p>Media Suffix:
<br /><input type="text" name="mediasuffix" size="8" value="png" /></p>

<p>For MP4, what is the width x height?
<br /><input type="text" name="media_width" size="8" /> x
<input type="text" name="media_height" size="8" /></p>

<p>Javascript URI:
<br /><input type="text" name="javascripturl" size="80" /></p>

<p>Publish Facebook?
<br /><input id="fb" type="checkbox" name="facebook" value="yes" />
<label for="fb">Yes</label></p>

<p><label for="facebook_text">Facebook text preview (editable):</label>
<br /><textarea id="facebook_text" name="facebook_text" rows="10" cols="70" disabled></textarea>
<input type="hidden" id="facebook_text_override" name="facebook_text_override" value="no" />
<br /><button type="button" id="facebook_text_regenerate" disabled>Regenerate from story</button>
<br /><span id="facebook_text_status" role="status">Preview requires JavaScript.
Facebook text will be generated from the story when publishing.</span></p>

<p>Allow Voting:
<br /><input type="checkbox" name="voting" value="yes" checked="checked" id="voting" />
<label for="voting">Yes</label></p>

<p><input type="checkbox" id="at_on" name="at_on" checked="checked">
<label for="at_on">Publish at Iowa Timestamp</label>:
<br /><input type="text" id="at" name="at" value="{$at}" /></p>

<p><input type="submit" value="Go!" /></p>
</form>
EOF;

$t->render('full.phtml');
