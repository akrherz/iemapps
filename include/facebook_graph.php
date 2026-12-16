<?php

const FACEBOOK_GRAPH_VERSION = 'v27.0';

function facebook_login_url($appId, $callback)
{
    if (empty($_SESSION['facebook_oauth_state'])) {
        $_SESSION['facebook_oauth_state'] = bin2hex(random_bytes(32));
    }

    return 'https://www.facebook.com/' . FACEBOOK_GRAPH_VERSION . '/dialog/oauth?' .
        http_build_query([
            'client_id' => $appId,
            'redirect_uri' => $callback,
            'state' => $_SESSION['facebook_oauth_state'],
            'response_type' => 'code',
            'scope' => 'pages_manage_posts,pages_read_engagement,pages_show_list',
        ], '', '&', PHP_QUERY_RFC3986);
}

function facebook_validate_state($state)
{
    $expected = $_SESSION['facebook_oauth_state'] ?? null;
    unset($_SESSION['facebook_oauth_state']);
    if (!is_string($state) || !is_string($expected) || !hash_equals($expected, $state)) {
        throw new RuntimeException('Facebook login state validation failed.');
    }
}

function facebook_http_request($method, $url, $params, $accessToken = null, $appSecret = null)
{
    $headers = ['Accept: application/json'];
    if ($accessToken !== null) {
        $headers[] = 'Authorization: Bearer ' . $accessToken;
        $params['appsecret_proof'] = hash_hmac('sha256', $accessToken, $appSecret);
    }
    $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    if ($method === 'GET' && $body !== '') {
        $url .= '?' . $body;
    }
    $curl = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false) {
        throw new RuntimeException('Facebook request failed: ' . $error);
    }
    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException("Facebook returned an invalid response (HTTP $status).");
    }
    if ($status < 200 || $status >= 300 || isset($data['error'])) {
        $message = $data['error']['message'] ?? "HTTP $status";
        throw new RuntimeException('Facebook request failed: ' . $message);
    }
    return $data;
}

function facebook_graph_request($method, $path, $params = [], $accessToken = null, $appSecret = null)
{
    $url = 'https://graph.facebook.com/' . FACEBOOK_GRAPH_VERSION . $path;
    return facebook_http_request($method, $url, $params, $accessToken, $appSecret);
}

function facebook_post_data($permalink, $message, $scheduledTime, $appurl)
{
    $data = ['link' => $permalink, 'message' => $message];
    if ($scheduledTime !== null) {
        $data['scheduled_publish_time'] = $scheduledTime;
        $data['published'] = false;
    } elseif ($appurl !== null) {
        $link = substr($appurl, 0, 1) === '/'
            ? 'https://mesonet.agron.iastate.edu' . $appurl : $appurl;
        $data['actions'] = json_encode(['link' => $link, 'name' => 'IEM Generator App']);
    }
    return $data;
}
