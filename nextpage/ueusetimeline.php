<?php
header('Content-Type: application/json');
require('../db.php');
require('../function/function.php');
blockedIP($_SERVER['REMOTE_ADDR']);

if (safetext(isset($_POST['page'])) && safetext(isset($_POST['userid'])) && safetext(isset($_POST['account_id'])) && safetext(isset($_COOKIE['loginkey'])) && safetext(isset($_POST['uniqid']))) {
    $page = safetext($_POST['page']);
    $userId = safetext($_POST['userid']);
    $loginid = safetext($_POST['account_id']);
    $loginkey = safetext($_COOKIE['loginkey']);
    $uniqid = safetext($_POST['uniqid']);

    $is_login = uwuzuUserLoginCheck($loginid, $loginkey, "user");
    if ($is_login === false) {
        echo json_encode(['success' => false, 'error' => 'bad_request']);
        exit;
    } elseif (is_sameUserid($userId, $is_login["userid"]) === true) {
        if (empty($uniqid)) {
            echo json_encode(['success' => false, 'error' => 'no_ueuse']);
            exit;
        }

        // データベースに接続
        try {
            $option = array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false
            );
            $pdo = new PDO('mysql:charset=utf8mb4;dbname=' . DB_NAME . ';host=' . DB_HOST, DB_USER, DB_PASS, $option);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'db_error']);
            exit;
        }

        if (!empty($pdo)) {
            $myUserData = getUserData($pdo, $userId);
            $myblocklist = safetext($myUserData["blocklist"]);
            $mybookmark = safetext($myUserData["bookmark"]);

            $itemsPerPage = 15;
            $pageNumber = $page;
            if ($pageNumber <= 0 || (!(is_numeric($pageNumber)))) {
                $pageNumber = 1;
            }
            $offset = ($pageNumber - 1) * $itemsPerPage;
            $innerLimit = $offset + $itemsPerPage;

            $blocked_accounts = sqlBlockAccountList('account', $myblocklist);

            $replace_pairs = array();
            $blocked_params_2 = array();
            foreach ($blocked_accounts['params'] as $ph => $val) {
                $new_ph = $ph . '_u2';
                $replace_pairs[$ph] = $new_ph;
                $blocked_params_2[$new_ph] = $val;
            }
            $blocked_sql_2 = !empty($replace_pairs)
                ? strtr($blocked_accounts['sql'], $replace_pairs)
                : $blocked_accounts['sql'];

            $sql = "
                SELECT * FROM (
                    (SELECT * FROM ueuse WHERE uniqid = :ueuseid {$blocked_accounts['sql']})
                    UNION
                    (SELECT * FROM ueuse WHERE rpuniqid = :rpueuseid {$blocked_sql_2} ORDER BY datetime ASC LIMIT :innerLimit)
                ) AS combined
                ORDER BY datetime ASC
                LIMIT :offset, :itemsPerPage
            ";

            $messageQuery = $pdo->prepare($sql);
            foreach ($blocked_accounts['params'] as $ph => $val) {
                $messageQuery->bindValue($ph, $val, PDO::PARAM_STR);
            }
            foreach ($blocked_params_2 as $ph => $val) {
                $messageQuery->bindValue($ph, $val, PDO::PARAM_STR);
            }
            $messageQuery->bindValue(':ueuseid', $uniqid, PDO::PARAM_STR);
            $messageQuery->bindValue(':rpueuseid', $uniqid, PDO::PARAM_STR);
            $messageQuery->bindValue(':innerLimit', $innerLimit, PDO::PARAM_INT);
            $messageQuery->bindValue(':offset', $offset, PDO::PARAM_INT);
            $messageQuery->bindValue(':itemsPerPage', $itemsPerPage, PDO::PARAM_INT);
            $messageQuery->execute();
            $message_array = $messageQuery->fetchAll();

            $parentMap = array();
            if ($offset === 0 && !empty($message_array)) {
                $targetParentIds = array();
                foreach ($message_array as $row) {
                    if (!empty($row["rpuniqid"]) && $row["rpuniqid"] !== $uniqid) {
                        $targetParentIds[$row["rpuniqid"]] = true;
                    }
                }

                if (!empty($targetParentIds)) {
                    $parentIdsList = array_keys($targetParentIds);
                    $inPlaceholders = array();
                    foreach ($parentIdsList as $idx => $pid) {
                        $inPlaceholders[] = ':parent_id_' . $idx;
                    }
                    $inClause = implode(',', $inPlaceholders);

                    $up_sql = "SELECT * FROM ueuse WHERE uniqid IN ({$inClause}) {$blocked_accounts['sql']} ORDER BY datetime ASC";
                    $up_messageQuery = $pdo->prepare($up_sql);
                    foreach ($parentIdsList as $idx => $pid) {
                        $up_messageQuery->bindValue(':parent_id_' . $idx, $pid, PDO::PARAM_STR);
                    }
                    foreach ($blocked_accounts['params'] as $ph => $val) {
                        $up_messageQuery->bindValue($ph, $val, PDO::PARAM_STR);
                    }
                    $up_messageQuery->execute();
                    $up_all = $up_messageQuery->fetchAll();

                    foreach ($up_all as $up_row) {
                        $parentMap[$up_row["uniqid"]][] = $up_row;
                    }
                }
            }

            $messages = array();
            foreach ($message_array as $row) {
                if (!empty($row["rpuniqid"]) && $row["rpuniqid"] !== $uniqid) {
                    if (isset($parentMap[$row["rpuniqid"]])) {
                        foreach ($parentMap[$row["rpuniqid"]] as $up_row) {
                            $up_row["up_uniqid"] = $up_row["uniqid"];
                            $messages[] = $up_row;
                        }
                    }
                }
                $messages[] = $row;
            }

            $messages = getDatasUeuse($pdo, $messages);

            //adsystem------------------

            $message['ads'] = "false";

            $today = date("Y-m-d H:i:s");

            $adsQuery = $pdo->prepare("SELECT * FROM ads WHERE start_date < :today AND limit_date > :today ORDER BY rand()");
            $adsQuery->bindValue(':today', $today);
            $adsQuery->execute();
            $adsresult = $adsQuery->fetch();
            if(!(empty($adsresult))){
                $message['ads'] = "true";
                $message['ads_url'] = $adsresult["url"];
                $message['ads_img_url'] = $adsresult["image_url"];
                $message['ads_memo'] = $adsresult["memo"];
            }
            //--------------------------

            $ueuseItems = array();
            if (!empty($messages)) {
                foreach ($messages as $value) {
                    $formatted = FormatUeuseItem($value, $myblocklist, $mybookmark, $pdo, $userId);
                    if ($formatted !== null) {
                        $ueuseItems[] = $formatted;
                    }
                }

                if ($message['ads'] === "true") {
                    $adsystem = array(
                        "type" => "Ads",
                        "url" => $message['ads_url'],
                        "imgurl" => $message['ads_img_url'],
                        "memo" => $message['ads_memo'],
                    );
                } else {
                    $adsystem = null;
                }

                $item = array(
                    "success" => true,
                    "ueuses" => $ueuseItems,
                    "ads" => $adsystem,
                );

                echo json_encode($item, JSON_UNESCAPED_UNICODE);
            } else {
                $item = array(
                    "success" => false,
                    "ueuses" => null,
                    "ads" => null,
                    "error" => "no_ueuse",
                );
                echo json_encode($item, JSON_UNESCAPED_UNICODE);
            }

            $pdo = null;
        }
    } else {
        echo json_encode(['success' => false, 'error' => '認証に失敗しました。(AUTH_INVALID)']);
        exit;
    }
} else {
    $item = array(
        "success" => false,
        "ueuses" => null,
        "ads" => null,
        "error" => "bad_request",
    );
    echo json_encode($item, JSON_UNESCAPED_UNICODE);
}
?>