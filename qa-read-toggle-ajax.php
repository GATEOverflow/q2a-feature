<?php
class qa_read_toggle_ajax
{
    public function match_request($request)
    {
        return $request === 'pread-toggle';
    }

    public function process_request($request)
    {
        header('Content-Type: application/json; charset=utf-8');

        $respond = function ($success, $data = array()) {
            echo json_encode(array_merge(array('success' => $success), $data));
            exit;
        };

        if (!qa_is_logged_in() || !qa_opt('qa_featured_enable_user_reads')) {
            $respond(false, array('error' => 'You are not allowed to change this read status.'));
        }

        if (!qa_check_form_security_code('user_read', qa_post_text('formcode'))) {
            $respond(false, array('error' => 'Your session has expired. Reload the page and try again.'));
        }

        $action = qa_post_text('action');
        $postid = (int)qa_post_text('postid');
        if (($action !== 'read' && $action !== 'unread') || $postid < 1) {
            $respond(false, array('error' => 'Invalid read status request.'));
        }

        $post = qa_db_read_one_assoc(
            qa_db_query_sub('SELECT postid FROM ^posts WHERE postid = # AND type = #', $postid, 'Q'),
            true
        );
        if (!$post) {
            $respond(false, array('error' => 'Question not found.'));
        }

        $userid = qa_get_logged_in_userid();
        if ($action === 'read') {
            qa_db_query_sub('INSERT IGNORE INTO ^userreads (userid, postid) VALUES (#, #)', $userid, $postid);
        } else {
            qa_db_query_sub('DELETE FROM ^userreads WHERE userid = # AND postid = #', $userid, $postid);
        }

        $respond(true, array('is_read' => $action === 'read', 'postid' => $postid));
    }
}
