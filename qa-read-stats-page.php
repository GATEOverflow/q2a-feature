<?php

class qa_read_stats_page
{
	private $urltoroot;
	private $directory;
    public function match_request($request)
    {
        return $request === 'read-stats';
    }
	function load_module($directory, $urltoroot)
    {
        $this->directory = $directory;
        $this->urltoroot = $urltoroot;
    }

    public function process_request($request)
    {
        $loggedInUserId = qa_get_logged_in_userid();
        $viewUserId = (int)qa_get('view_userid');
        $viewingOtherUser = false;

        if ($viewUserId > 0 && qa_get_logged_in_level() >= QA_USER_LEVEL_ADMIN) {
            $userid = $viewUserId;
            $viewingOtherUser = true;
        } else {
            $userid = $loggedInUserId;
        }

        if (!$userid) {
            $content = qa_content_prepare();
            $content['error'] = qa_lang('featured_lang/login_required');
            return $content;
        }

        if ($viewingOtherUser && !qa_userid_to_handle($userid)) {
            $content = qa_content_prepare();
            $content['error'] = 'User not found.';
            return $content;
        }
		
		// --- Default range (last 3 months) ---
		$today = date('Y-m-d');
		$threeMonthsAgo = date('Y-m-d', strtotime('-3 months'));

		$fromParam = qa_get('from');
		$toParam   = qa_get('to');

		$fromDate = $fromParam ?: $threeMonthsAgo;
		$toDate   = $toParam   ?: $today;
		
		$fromProvided = $fromParam ? 'true' : 'false';
		$toProvided   = $toParam   ? 'true' : 'false';

        // --- Get "compare_userids" from query string (comma separated) ---
        $compareIdsParam = qa_get('compare_userids');
        $compareUserIds = [];
        if ($compareIdsParam) {
            $compareUserIds = array_filter(array_map('intval', explode(',', $compareIdsParam)));
        }

        // --- Logged-in user ---
        $userHandle = qa_userid_to_handle($userid);

        // --- Comparison users ---
        $compareUsers = [];
        foreach ($compareUserIds as $cid) {
            $compareUsers[] = [
                'id' => $cid,
                'handle' => qa_userid_to_handle($cid),
            ];
        }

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


        // --- Function: fetch reads for a user ---
        $fetchUserReads = function ($uid, $fromDate, $toDate) {
            $rows = qa_db_read_all_assoc(qa_db_query_sub(
                'SELECT ur.postid, ur.read_date, p.categoryid
                 FROM ^userread_events ur
                 JOIN ^posts p ON p.postid = ur.postid
                 WHERE ur.userid = #
				 AND ur.read_date BETWEEN $ AND $
                 ORDER BY ur.read_date ASC',
                $uid, $fromDate, $toDate
            ));

            $agg = [];
            foreach ($rows as $row) {
                $date = date('Y-m-d', strtotime($row['read_date']));
                $catid = $row['categoryid'] !== null ? (int)$row['categoryid'] : 0;
                if (!isset($agg[$date])) {
                    $agg[$date] = [
                        'date' => $date,
                        'timestamp' => strtotime($date) * 1000, // JS expects ms
                        'categories' => []
                    ];
                }
                if (!isset($agg[$date]['categories'][$catid])) {
                    $agg[$date]['categories'][$catid] = 0;
                }
                $agg[$date]['categories'][$catid]++;
            }
            ksort($agg);
            return array_values($agg);
        };

        // --- Fetch main + comparison data ---
        $flatData = $fetchUserReads($userid,$fromDate, $toDate);
        $compareData = [];
        foreach ($compareUsers as $u) {
            $compareData[] = [
                'handle' => $u['handle'],
                'id' => $u['id'],
                'data' => $fetchUserReads($u['id'],$fromDate, $toDate),
            ];
        }

        // --- Categories for JS ---
        $jsCategories = [];
        foreach ($categories as $c) {
            $jsCategories[] = ['id' => (int)$c['categoryid'], 'title' => $c['title']];
        }
        $jsCategories[] = ['id' => 0, 'title' => qa_lang('featured_lang/uncategorized')];

        // --- Page setup ---
        $compareHandles = array_column($compareUsers, 'handle');
        $allHandles = array_merge([$userHandle], $compareHandles);
        $titleSuffix = implode(' vs ', $allHandles);

        $content = qa_content_prepare();
        $content['title'] = qa_lang('featured_lang/reading_analytics') . ' — ' . qa_html($titleSuffix);

		// --- Info banner ---
		$infoBox = '
		<div class="qa-info-box">
			<p>Note: <ol>
				<li> ' . qa_lang_html('featured_lang/info_stats') . '</li>
				<li> ' . qa_lang_html('featured_lang/info_leaderboard') . '<a href="' . qa_path_html('read-leaderboard') . '"> ' . qa_lang_html('featured_lang/go_to_leaderboard') . '</a></li>
				<li> ' . qa_lang_html('featured_lang/info_read_questions'). '<a href="' . qa_path_html('read') . '"> ' . qa_lang_html('featured_lang/go_to_read_list') . '</a></li>				
				</ol>			
			</p>
		</div>';

        // --- HTML & JS ---
        $html = $infoBox . '
			<div class="q2a-stats-toolbar">
				<div class="q2a-compare-card">
					<label for="compare_usersearch"><strong>' . qa_lang('featured_lang/add_compare_users') . ':</strong></label>
					<div class="q2a-compare-search">
						<input type="text" placeholder="' . qa_lang('featured_lang/search_users') . '" id="compare_usersearch" autocomplete="off">
						<div class="compare_us_progress"><div>' . qa_lang('featured_lang/loading') . '…</div></div>
					</div>
					<div id="compare_ajaxsearch_results"></div>
					<div id="selectedUsers" class="q2a-selected-users"></div>
					<button type="button" id="compareUsersBtn" class="qa-form-tall-button q2a-button q2a-button-primary">' . qa_lang('featured_lang/compare_button') . '</button>
				</div>

				<form id="filterForm" class="q2a-filter-card" onsubmit="return false;">
					<label>' . qa_lang('featured_lang/from') . '<input type="date" id="fromDate"></label>
					<label>' . qa_lang('featured_lang/to') . '<input type="date" id="toDate"></label>
					<div class="q2a-category-filter"><span class="q2a-field-label">' . qa_lang('featured_lang/categories') . '</span>
						<div class="q2a-multiselect" data-select-id="categorySelect">
							<button type="button" class="q2a-multiselect-trigger" aria-haspopup="listbox" aria-expanded="false">
								<span class="q2a-multiselect-summary">' . qa_lang('featured_lang/all_categories') . '</span><span class="q2a-multiselect-chevron" aria-hidden="true"></span>
							</button>
							<div class="q2a-multiselect-menu" role="listbox" aria-multiselectable="true" hidden>
								<label class="q2a-multiselect-option"><input type="checkbox" value="__all__" checked><span>' . qa_lang('featured_lang/all_categories') . '</span></label>';

        foreach ($jsCategories as $c) {
			$html .= '<label class="q2a-multiselect-option"><input type="checkbox" value="' . qa_html($c['id']) . '"><span>' . qa_html($c['title']) . '</span></label>';
        }

        $html .= '
							</div>
							<select id="categorySelect" class="q2a-native-select" multiple aria-hidden="true" tabindex="-1" aria-label="' . qa_lang('featured_lang/categories') . '">
								<option value="__all__" selected>' . qa_lang('featured_lang/all_categories') . '</option>';
		foreach ($jsCategories as $c) {
			$html .= '<option value="' . qa_html($c['id']) . '">' . qa_html($c['title']) . '</option>';
		}
		$version = 2.4;
		$html .= '
							</select>
						</div>
					</div>
					<button type="button" id="applyFilter" class="qa-form-tall-button">' . qa_lang('featured_lang/filter') . '</button>
					<button type="button" id="resetFilter" class="qa-form-tall-button">' . qa_lang('featured_lang/reset') . '</button>
				</form>
			</div>

			<div id="chartContainer"></div>
			<div id="chartContainerByCategory"></div>
			<link rel="stylesheet" href="' . $this->urltoroot . 'qa-read-analytics.css?v=' . $version. '">
			<script src="' . $this->urltoroot . 'qa-read-analytics.js?v=' . $version . '"></script>
			<script src="https://cdn.canvasjs.com/canvasjs.min.js"></script>
			<script type="text/javascript">
			const fromProvided = '.$fromProvided.';
			const toProvided   = '.$toProvided.';
			$(document).ready(function(){

				// Hide loading spinner initially
				$(".compare_us_progress").hide();
				
				// ------------------------------
				// USER SELECTION + SEARCH
				// ------------------------------
				let selectedHandles = new Map();
				const userName = ' . qa_js($userHandle) . ';
				const viewUserId = ' . (int)$userid . ';
				selectedHandles.set(userName, {id: viewUserId, handle:userName});
				const compareData = ' . json_encode($compareData, JSON_NUMERIC_CHECK) . ';
				compareData.forEach(u => selectedHandles.set(u.handle, {id:u.id, handle:u.handle}));

				function renderSelected() {
					const selectedContainer = $("#selectedUsers").empty();
					selectedHandles.forEach((v,h)=>{
						const chip = $("<span>").addClass("q2a-user-chip").text(h);
						if(h!==userName) {
							$("<button>", {type:"button", class:"q2a-user-chip-remove", "aria-label":"Remove "+h, text:"×"})
								.on("click", function(){ selectedHandles.delete(h); renderSelected(); })
								.appendTo(chip);
						}
						selectedContainer.append(chip);
					});
				}
				renderSelected();

				// AJAX search
				$("#compare_usersearch").keyup(function(){
					let username = $(this).val().trim();
					if(username===""){ $("#compare_ajaxsearch_results").hide(); return; }
					$(".compare_us_progress").show();
					$.ajax({
						type:"POST",
						url:"' . qa_path('pread-stats') . '",
						data:{ ajax:username },
						success:function(htmldata){
							$("#compare_ajaxsearch_results").html(htmldata).show();
							$(".compare_us_progress").hide();
						},
						error:function(){ $("#compare_ajaxsearch_results").html("' . qa_lang('featured_lang/server_error') . '").show(); $(".compare_us_progress").hide(); }
					});
				});

				// Add from search results
				window.to_add_username = function(handle, userid){
					if(!selectedHandles.has(handle)){
						selectedHandles.set(handle, {id:userid, handle:handle});
						renderSelected();
					}
					$("#compare_ajaxsearch_results").hide();
					$("#compare_usersearch").val("");
				};

				// Compare button
				$("#compareUsersBtn").click(function(){
					let userIds = [];
					selectedHandles.forEach((v,h)=>{ if(h!==userName && v.id) userIds.push(v.id); });

					let fromVal = $("#fromDate").val();
					let toVal   = $("#toDate").val();

					let url = "'.qa_path_html('read-stats').'";
					let params = [];

					if (viewUserId !== ' . (int)$loggedInUserId . ') params.push("view_userid="+viewUserId);
					if(userIds.length > 0) params.push("compare_userids="+userIds.join(","));
					if(fromProvided && fromVal) params.push("from="+fromVal);
					if(toProvided && toVal)     params.push("to="+toVal);

					if(params.length > 0) url += "?" + params.join("&");

					window.location.href = url;
				});


				/* ------------------------------
				CHARTS
				------------------------------ */
				const allData = ' . json_encode($flatData, JSON_NUMERIC_CHECK) . ';
				const allCategories = ' . json_encode($jsCategories, JSON_NUMERIC_CHECK) . ';

				function getSelectedCategoryIds() {
					var sel = Array.from(document.getElementById("categorySelect").selectedOptions).map(o=>o.value);
					if(sel.length===0 || sel.includes("__all__")) return null;
					return sel.map(s=>parseInt(s,10));
				}

				function buildDataPoints(dayRows, selectedCategoryIds){
					var pts=[];
					dayRows.forEach(function(day){
						var sum=0;
						var cats=day.categories||{};
						if(!selectedCategoryIds){ for(var cid in cats) sum+=cats[cid]; }
						else selectedCategoryIds.forEach(cid=>{ if(cats[cid]) sum+=cats[cid]; });
						pts.push({x:day.timestamp, y:sum, label:day.date});
					});
					return pts;
				}

				// Chart 1: Total Reads
				var chart = new CanvasJS.Chart("chartContainer",{
					animationEnabled:true, exportEnabled:true, theme:(document.documentElement.getAttribute("data-theme")==="dark"?"dark1":"light1"),
					title:{ text:"' . qa_lang('featured_lang/questions_read_total') . '" },
					axisY:{ title:"' . qa_lang('featured_lang/num_reads') . '", includeZero:true },
					axisX:{ title:"' . qa_lang('featured_lang/date') . '", labelAngle:-45, xValueType:"dateTime", labelFormatter:e=>CanvasJS.formatDate(e.value,"DD MMM YY") },
					toolTip:{ shared:true },
					legend:{ cursor:"pointer", itemclick:e=>{ e.dataSeries.visible=!e.dataSeries.visible; chart.render(); } },
					data:[]
				});

				// Chart 2: Reads per Category
				var chartByCat = new CanvasJS.Chart("chartContainerByCategory",{
					animationEnabled:true, exportEnabled:true, theme:(document.documentElement.getAttribute("data-theme")==="dark"?"dark1":"light1"),
					title:{ text:"' . qa_lang('featured_lang/reads_by_category') . '" },
					axisY:{ title:"' . qa_lang('featured_lang/reads_per_category') . '", includeZero:true },
					axisX:{ title:"' . qa_lang('featured_lang/date') . '", labelAngle:-45, xValueType:"dateTime", labelFormatter:e=>CanvasJS.formatDate(e.value,"DD MMM YY") },
					toolTip:{
						shared:true,
						content:function(e){
							var str = CanvasJS.formatDate(e.entries[0].dataPoint.x, "DD MMM YYYY")+"<br/>";
							e.entries.forEach(function(entry){ str += entry.dataSeries.name+": "+entry.dataPoint.y+"<br/>"; });
							return str;
						}
					},
					legend:{ cursor:"pointer", itemclick:e=>{ e.dataSeries.visible=!e.dataSeries.visible; chartByCat.render(); } },
					data:[]
				});

				// Render both charts
				function renderFlow(mainDays, compareUsers){
					var selIds = getSelectedCategoryIds();

					// Chart 1 data
					var allSeries=[{type:"line",markerSize:6,lineThickness:3,name:userName,showInLegend:true,dataPoints:buildDataPoints(mainDays,selIds)}];
					compareUsers.forEach(u=>{ allSeries.push({type:"line",markerSize:6,lineThickness:1.5,lineDashType:"dash",name:u.handle,showInLegend:true,dataPoints:buildDataPoints(u.data,selIds)}); });
					chart.options.data=allSeries; chart.render();

					// Chart 2 data (per category)
					var catLines=[]; var catsToUse = selIds?selIds:allCategories.map(c=>c.id);
					var firstCategoryId = catsToUse.length>0?catsToUse[0]:null;
					catsToUse.forEach(cid=>{
						var cat = allCategories.find(c=>c.id===cid);
						var isVisible = (cid===firstCategoryId);
						var userPts = mainDays.map(day=>({x:day.timestamp,y:(day.categories[cid]||0)}));
						catLines.push({type:"line",markerSize:6,lineThickness:3,showInLegend:true,visible:isVisible,name:(cat?cat.title:"Unknown")+" ("+userName+")",dataPoints:userPts});
						compareUsers.forEach(u=>{
							var comparePts = u.data.map(day=>({x:day.timestamp,y:(day.categories[cid]||0)}));
							catLines.push({type:"line",markerSize:6,lineThickness:1.5,lineDashType:"dash",showInLegend:true,visible:isVisible,name:(cat?cat.title:"Unknown")+" ("+u.handle+")",dataPoints:comparePts});
						});
					});
					chartByCat.options.data=catLines; chartByCat.render();
				}
				
				(function setDefaultDates(){
					// Server values injected directly
					$("#toDate").val("'.$toDate.'");
					$("#fromDate").val("'.$fromDate.'");
				})();


				// Apply Filter
				$("#applyFilter").click(function(){
					var fromVal=$("#fromDate").val(), toVal=$("#toDate").val();

					const serverFrom = new Date("'.$fromDate.'");
					const serverTo   = new Date("'.$toDate.'");

					
					// if requested range is outside loaded window, reload
					if ((fromVal && new Date(fromVal) < serverFrom) || (toVal && new Date(toVal) > serverTo)) {
						let url = "'.qa_path_html('read-stats').'?from="+fromVal+"&to="+toVal;
						
						// preserve compare_userids
						let compareIds = Array.from(selectedHandles.values())
										 .filter(u => u.id && u.handle !== userName)
										 .map(u => u.id);
						if(compareIds.length > 0) url += "&compare_userids="+compareIds.join(",");
						if (viewUserId !== ' . (int)$loggedInUserId . ') url += "&view_userid="+viewUserId;

						window.location.href = url;
						return;
					}


	
					var fromTime=fromVal?new Date(fromVal).getTime():null, toTime=toVal?new Date(toVal).getTime()+86400000:null;
					function withinRange(day){ if(fromTime && day.timestamp<fromTime) return false; if(toTime && day.timestamp>=toTime) return false; return true; }
					var filteredMain = allData.filter(withinRange);
					var filteredCompare = Array.from(selectedHandles.entries()).filter(([h,v])=>h!==userName).map(([h,v])=>({handle:h,data:(compareData.find(u=>u.handle===h)||{data:[]}).data.filter(withinRange)}));
					renderFlow(filteredMain, filteredCompare);
				});

				// Reset Filter
				$("#resetFilter").click(function(){
					$("#fromDate").val(""); $("#toDate").val("");
					$("#categorySelect option").prop("selected",function(){ return this.value==="__all__"; }).trigger("change");
					var filteredCompare = Array.from(selectedHandles.entries()).filter(([h,v])=>h!==userName).map(([h,v])=>({handle:h,data:(compareData.find(u=>u.handle===h)||{data:[]}).data}));
					renderFlow(allData, filteredCompare);
				});

				// Initial render
				renderFlow(allData, Array.from(selectedHandles.entries()).filter(([h,v])=>h!==userName).map(([h,v])=>({handle:h,data:(compareData.find(u=>u.handle===h)||{data:[]}).data})));

			});
			</script>';

        $content['custom'] = $html;

        // --- Restricted-tag read analysis ---
        

        // --- Restricted-tag aggregation ---
        $restrictedTagOption = (string)qa_opt('qa-filtertags-global');
        $restrictedTags = [];
        foreach (preg_split('/[,]+/', $restrictedTagOption) ?: [] as $tagName) {
            $tagName = trim($tagName);
            if ($tagName !== '') {
                $restrictedTags[strtolower($tagName)] = $tagName;
            }
        }

        $analysisUsers = array_merge([['id' => $userid, 'handle' => $userHandle]], $compareUsers);
        $restrictedTagAnalysis = [];

        foreach ($analysisUsers as $analysisUser) {
            $rows = qa_db_read_all_assoc(qa_db_query_sub(
                'SELECT DISTINCT ur.postid, p.tags
                 FROM ^userread_events ur
                 JOIN ^posts p ON p.postid = ur.postid
                 WHERE ur.userid = #
                   AND ur.read_date BETWEEN $ AND $
                   AND p.type = $',
                (int)$analysisUser['id'], $fromDate, $toDate, 'Q'
            ));

            $tagCounts = [];
            $restrictedQuestionIds = [];

            foreach ($rows as $row) {
                $questionId = (int)$row['postid'];
                $questionTags = preg_split('/[\s,]+/u', (string)$row['tags']) ?: [];
                $matchedTagKeys = [];

                foreach ($questionTags as $questionTag) {
                    $questionTag = trim($questionTag);
                    if ($questionTag === '') {
                        continue;
                    }

                    $tagKey = strtolower($questionTag);
                    if (isset($restrictedTags[$tagKey])) {
                        $matchedTagKeys[$tagKey] = true;
                        $restrictedQuestionIds[$questionId] = true;
                    }
                }

                foreach ($matchedTagKeys as $tagKey => $unused) {
                    $tagCounts[$tagKey] = isset($tagCounts[$tagKey]) ? $tagCounts[$tagKey] + 1 : 1;
                }
            }

            $tagResults = [];
            foreach ($restrictedTags as $tagKey => $tagName) {
                $tagResults[] = [
                    'tag' => $tagName,
                    'count' => isset($tagCounts[$tagKey]) ? $tagCounts[$tagKey] : 0,
                ];
            }

            $restrictedTagAnalysis[] = [
                'handle' => $analysisUser['handle'],
                'id' => (int)$analysisUser['id'],
                'total' => count($restrictedQuestionIds),
                'tags' => $tagResults,
            ];
        }
		$tagAnalysisHtml = '';
		if(qa_get_logged_in_level() >= QA_USER_LEVEL_ADMIN) {
			$tagAnalysisHtml = '<h3 class="q2a-restricted-heading">' . qa_lang_html('featured_lang/restricted_tag_analysis') . '</h3>';
			if (count($restrictedTags) === 0) {
				$tagAnalysisHtml .= '<p>' . qa_lang_html('featured_lang/no_restricted_tags') . '</p>';
			} else {
				$tagAnalysisHtml .= '<div class="q2a-restricted-table-wrap"><table class="qa-form-wide q2a-restricted-table"><thead><tr>';
				$tagAnalysisHtml .= '<th>' . qa_lang_html('featured_lang/restricted_tag') . '</th>';
				foreach ($restrictedTagAnalysis as $analysis) {
					$tagAnalysisHtml .= '<th>' . qa_html($analysis['handle']) . '</th>';
				}
				$tagAnalysisHtml .= '</tr></thead><tbody>';

				foreach ($restrictedTags as $tagKey => $tagName) {
					$rowHtml = '<tr><td><strong>' . qa_html($tagName) . '</strong></td>';
					$show_tag = 0;

					foreach ($restrictedTagAnalysis as $analysis) {
						$tagCount = 0;

						foreach ($analysis['tags'] as $tag) {
							if (strtolower($tag['tag']) === $tagKey) {
								$tagCount = $tag['count'];
								break;
							}
						}

						if ($tagCount > 0) {
							$show_tag = 1;
						}

						$rowHtml .= '<td>' . ($tagCount > 0 ? (int)$tagCount : 0) . '</td>';
					}

					$rowHtml .= '</tr>';

					if ($show_tag === 1) {
						$tagAnalysisHtml .= $rowHtml;
					}
				}

				$tagAnalysisHtml .= '<tr><td><strong>' . qa_lang_html('featured_lang/total_restricted_questions') . '</strong></td>';
				foreach ($restrictedTagAnalysis as $analysis) {
					$tagAnalysisHtml .= '<td><strong>' . (int)$analysis['total'] . '</strong></td>';
				}
				$tagAnalysisHtml .= '</tr></tbody></table></div>';
			}
		}

        $content['custom'] .= $tagAnalysisHtml;

        return $content;
    }
}
