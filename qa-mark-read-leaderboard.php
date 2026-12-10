<?php
class mark_read_leaderboard {
    private $urltoroot;
	private $directory;
    public function match_request($request) {
        return $request == 'read-leaderboard';
    }
    function load_module($directory, $urltoroot)
    {
        $this->directory = $directory;
        $this->urltoroot = $urltoroot;
    }

    public function process_request($request) {
        // Yesterday by default
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $from = qa_get('from') ?: $yesterday;
        $to   = qa_get('to')   ?: $yesterday;

        $min_reads = (int)qa_opt('leaderboard_min_reads');
        $maxRank   = (int)qa_opt('leaderboard_max_users');

        // Load categories
		$allowed_cats = array_filter(array_map('trim', explode(',', qa_opt('user_read_allowed_categories'))));

		if (count($allowed_cats)) {
			$placeholders = implode(',', array_fill(0, count($allowed_cats), '$'));
			$query = qa_db_query_sub(
				'SELECT categoryid, title FROM ^categories WHERE categoryid IN (' . $placeholders . ') ORDER BY title',
				...$allowed_cats
			);
		} else {
			// No restriction (empty option)
			$query = qa_db_query_sub('SELECT categoryid, title FROM ^categories ORDER BY title');
		}

		$categories = qa_db_read_all_assoc($query);

        // Load all user reads in range (with category)
        $rows = qa_db_read_all_assoc(qa_db_query_sub(
            'SELECT u.userid, u.handle, u.flags, u.email, u.avatarblobid, 
                    p.categoryid, COUNT(ur.postid) as read_count
             FROM ^userread_events ur
             JOIN ^users u ON u.userid = ur.userid
             JOIN ^posts p ON p.postid = ur.postid
             WHERE ur.read_date BETWEEN $ AND $
             GROUP BY u.userid, u.handle, u.flags, u.email, u.avatarblobid, p.categoryid',
             $from, $to
        ));

        // Transform into structured array per user
        $userData = [];
        foreach ($rows as $r) {
            $uid = $r['userid'];
            if (!isset($userData[$uid])) {
                $userData[$uid] = [
                    'userid' => $uid,
                    'handle' => $r['handle'],
                    'flags' => $r['flags'],
                    'email' => $r['email'],
                    'avatarblobid' => $r['avatarblobid'],
                    'categories' => [],
                ];
            }
            $userData[$uid]['categories'][$r['categoryid']] = (int)$r['read_count'];
        }

        $content = qa_content_prepare();
        $content['description'] = 'Leaderboard of GATE Overflow users by the number of questions they have read and marked while preparing for GATE CSE.';
        $content['title'] = qa_lang('featured_lang/leaderboard_title');

        // Filter controls
		$infoBox = '
		<div class="qa-info-box">
			<p>Note: <ol>
				<li> ' . qa_lang_html('featured_lang/info_leaderboard_intro') . '</li>
				<li> ' . qa_lang_html('featured_lang/info_read_stats') . '<a href="' . qa_path_html('read-stats') . '"> ' . qa_lang_html('featured_lang/go_to_stats') . '</a></li>
				<li> ' . qa_lang_html('featured_lang/info_read_questions'). '<a href="' . qa_path_html('read') . '"> ' . qa_lang_html('featured_lang/go_to_read_list') . '</a></li>				
				</ol>			
			</p>
		</div>';

        $html = $infoBox.'<div class="q2a-leaderboard-controls">
                    <label>' . qa_lang('featured_lang/from') . '<input type="date" id="fromDate" value="' . qa_html($from) . '"></label>
                    <label>' . qa_lang('featured_lang/to') . '<input type="date" id="toDate" value="' . qa_html($to) . '"></label>
                    <div class="q2a-leaderboard-category"><span class="q2a-field-label">' . qa_lang('featured_lang/category') . '</span>
                        <div class="q2a-multiselect" data-select-id="categorySelect">
                            <button type="button" class="q2a-multiselect-trigger" aria-haspopup="listbox" aria-expanded="false">
                                <span class="q2a-multiselect-summary">' . qa_lang('featured_lang/all_categories') . '</span><span class="q2a-multiselect-chevron" aria-hidden="true"></span>
                            </button>
                            <div class="q2a-multiselect-menu" role="listbox" aria-multiselectable="true" hidden>
                                <label class="q2a-multiselect-option"><input type="checkbox" value="__all__" checked><span>' . qa_lang('featured_lang/all_categories') . '</span></label>';
        foreach ($categories as $c) {
            $html .= '<label class="q2a-multiselect-option"><input type="checkbox" value="' . (int)$c['categoryid'] . '"><span>' . qa_html($c['title']) . '</span></label>';
        }
        $html .= '           </div>
                            <select id="categorySelect" class="q2a-native-select" multiple aria-hidden="true" tabindex="-1" aria-label="' . qa_lang('featured_lang/category') . '">
                                <option value="__all__" selected>' . qa_lang('featured_lang/all_categories') . '</option>';
        foreach ($categories as $c) {
            $html .= '<option value="' . (int)$c['categoryid'] . '">' . qa_html($c['title']) . '</option>';
        }
        $html .= '           </select>
                        </div>
                    </div>
                    <button id="applyFilter" class="qa-form-tall-button q2a-leaderboard-button">' . qa_lang('featured_lang/filter') . '</button>
					<div class="q2a-leaderboard-badges">
						<span>' . qa_lang('featured_lang/min_reads') . ': <strong>' . (int)$min_reads . '</strong></span>
						<span>' . strtr(qa_lang('featured_lang/showing_top'), ['^' => $maxRank]) . '</span>
					</div>
                 </div>';

        // Leaderboard table container
        $html .= '<h3 id="leaderboardTitle"></h3>';
        $version = 2.3;
        $html .= '<div id="leaderboardTable" class="q2a-leaderboard-table-wrap"></div>';
        $html .= '<link rel="stylesheet" href="' . $this->urltoroot . 'qa-read-analytics.css?v=' . $version. '">';
        $html .= '<script src="' . $this->urltoroot . 'qa-read-analytics.js?v=' . $version . '"></script>';
        
        // Admin features: show restricted question counts
        $isAdmin = qa_get_logged_in_level() >= QA_USER_LEVEL_ADMIN;

        // Count distinct questions carrying any globally restricted tag.
        $restrictedCounts = [];
        $restrictedTags = [];
        foreach (preg_split('/[,]+/', (string)qa_opt('qa-filtertags-global')) ?: [] as $tagName) {
            $tagName = trim($tagName);
            if ($tagName !== '') {
                $restrictedTags[strtolower($tagName)] = true;
            }
        }

        if (count($restrictedTags)) {
            $restrictedRows = qa_db_read_all_assoc(qa_db_query_sub(
                'SELECT DISTINCT ur.userid, ur.postid, p.tags
                 FROM ^userread_events ur
                 JOIN ^posts p ON p.postid = ur.postid
                 WHERE ur.read_date BETWEEN $ AND $',
                $from, $to
            ));

            foreach ($restrictedRows as $r) {
                $questionTags = preg_split('/[\s,]+/u', (string)$r['tags']) ?: [];
                foreach ($questionTags as $questionTag) {
                    if (isset($restrictedTags[strtolower(trim($questionTag))])) {
                        $uid = (int)$r['userid'];
                        $postid = (int)$r['postid'];
                        if (!isset($restrictedCounts[$uid])) {
                            $restrictedCounts[$uid] = [];
                        }
                        $restrictedCounts[$uid][$postid] = true;
                        break;
                    }
                }
            }
        }

        if ($isAdmin) {
            foreach ($userData as &$u) {
                $uid = (int)$u['userid'];
                $u['restricted_count'] = isset($restrictedCounts[$uid]) ? count($restrictedCounts[$uid]) : 0;
            }
            unset($u);
        }

        // Pass data to JS
        $html .= '<script>
            const allUsers = ' . json_encode(array_values($userData)) . ';
            const allCategories = ' . json_encode($categories) . ';
            const minReads = ' . $min_reads . ';
            const maxRank = ' . $maxRank . ';
            const isAdmin = ' . ($isAdmin ? 'true' : 'false') . ';
            const statsBase = "' . qa_path_html('read-stats') . '";

            // --- Render Leaderboard ---
            function renderLeaderboard(filteredUsers, selectedCats) {
                let totals = filteredUsers.map(u => {
                    let total = 0;
                    for (const cid in u.categories) total += u.categories[cid];
                    return { ...u, total };
                }).filter(u => u.total >= minReads);

                totals.sort((a,b) => b.total - a.total || a.handle.localeCompare(b.handle));

                let prevTotal=null, prevRank=0, pos=0;
                totals.forEach(u => {
                    pos++;
                    if (u.total === prevTotal) u.rank = prevRank;
                    else u.rank = pos;
                    prevTotal = u.total;
                    prevRank = u.rank;
                });

                totals = totals.filter(u => u.rank <= maxRank);

                

                // --- Build HTML ---
                let html = "<table class=\'qa-form-tall-table leaderboard-table\'>";
                html += "<thead><tr><th>Rank</th><th>User</th><th>Total Reads</th>";
                if (isAdmin) html += "<th>Restricted Questions</th>";

                let showCategoryCols = !(selectedCats.includes("__all__") || selectedCats.length===0 || selectedCats.length===1);
                let catsToShow = [];
                if (showCategoryCols) {
                    catsToShow = allCategories.filter(c => selectedCats.includes(c.categoryid.toString()));
                    catsToShow.forEach(c => {
                        html += "<th>"+c.title+"</th>";
                    });
                }
                html += "</tr></thead><tbody>";

                if (totals.length === 0) {
                    let colspan = (isAdmin ? 4 : 3) + (showCategoryCols ? catsToShow.length : 0);
                    html += "<tr><td colspan=\'"+colspan+"\' class=\'q2a-leaderboard-empty\'>No results</td></tr>";
                } else {
                    totals.forEach(u => {
                        let medal = (u.rank==1?"🥇":(u.rank==2?"🥈":(u.rank==3?"🥉":"")));
                        html += "<tr><td>"+medal+u.rank+"</td>";
                        html += "<td><a href=\'index.php?qa=user/"+u.handle+"\'>"+u.handle+"</a></td>";
                        html += "<td class=\'q2a-number-cell\'>"+u.total+"</td>";
                        if (isAdmin) {
                            html += "<td class=\'q2a-number-cell\'><a href=\'"+statsBase+"?view_userid="+u.userid+"&from="+encodeURIComponent(document.getElementById("fromDate").value)+"&to="+encodeURIComponent(document.getElementById("toDate").value)+"\' class=\'qa-stat-link\'>"+u.restricted_count+"</a></td>";
                        }
                        if (showCategoryCols) {
                            catsToShow.forEach(c => {
                                let val = u.categories[c.categoryid] ? u.categories[c.categoryid] : 0;
                                html += "<td class=\'q2a-number-cell\'>"+val+"</td>";
                            });
                        }
                        html += "</tr>";
                    });
                }
                html += "</tbody></table>";
                document.getElementById("leaderboardTable").innerHTML = html;
            }

            // --- Apply Filter ---
            document.getElementById("applyFilter").addEventListener("click", () => {
                const cats = Array.from(document.getElementById("categorySelect").selectedOptions).map(o => o.value);
                let filtered = allUsers.map(u => {
                    let filteredCats = {};
                    for (const cid in u.categories) {
                        if (cats.includes("__all__") || cats.length===0 || cats.includes(cid.toString())) {
                            filteredCats[cid] = u.categories[cid];
                        }
                    }
                    return { ...u, categories: filteredCats };
                });
                renderLeaderboard(filtered, cats);
            });

            // --- Reload when dates change ---
            document.getElementById("fromDate").addEventListener("change", reloadWithDates);
            document.getElementById("toDate").addEventListener("change", reloadWithDates);
            function reloadWithDates(){
                const from = document.getElementById("fromDate").value;
                const to = document.getElementById("toDate").value;
                const url = new URL(window.location.href);
                url.searchParams.set("from", from);
                url.searchParams.set("to", to);
                window.location.href = url.toString();
            }

            // --- Initial Render ---
            renderLeaderboard(allUsers, ["__all__"]);
        </script>';

        $content['custom'] = $html;
        return $content;
    }
}
