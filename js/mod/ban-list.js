var banlist_init = function(token, my_boards, inMod) {
  inMod = !inMod;

  var lt;

  var selected = {};

  var time = function() { return Date.now()/1000|0; }

  // reason / message are HTML the server already escaped; the other fields are plain text.
  var esc = function(s) {
    return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  };

  $.getJSON(inMod ? ("?/bans.json/"+token) : token, function(t) {
    $("#banlist").on("new-row", function(e, drow, el) {
      var sel = selected[drow.id];
      if (sel) {
        $(el).find('input.unban').prop("checked", true);
      }
      $(el).find('input.unban').on("click", function() {
        selected[drow.id] = $(this).prop("checked");
      });


      if (drow.expires && drow.expires != 0 && drow.expires < time()) {
        $(el).find("td").css("text-decoration", "line-through");
      }
    });

    var selall = "<input type='checkbox' id='select-all' style='float: left;'>";

    // Reason cell is shared by both views. Kept deliberately spare: just the reason,
    // a "seen" tick, and (staff only) the fingerprint-reach / ban-type badges. The
    // banned post itself lives behind "Display all attached posts", not inline here.
    var fmt_reason = function(f) {
	var add = "";
        if (f.seen == 1) add += "<i class='fa fa-check' title='"+_("Seen")+"'></i>";

	// Imgboard: fold the fingerprint bans into this list - show how many fingerprint
	// identifiers a ban also covers, plus a tag for screamer / blacklist bans. The
	// cloaked feed (janitors, public) omits these fields, so no badge shows there.
	if (inMod) {
	  if (f.fp_links && (f.fp_links|0) > 0)
	    add += "<span title='"+_("This ban also covers")+" "+(f.fp_links|0)+" "+_("fingerprint identifier(s)")+"' style='display:inline-block;margin-left:4px;padding:0 4px;border-radius:3px;background:#555;color:#fff;font-size:10px;line-height:15px'>FP&times;"+(f.fp_links|0)+"</span>";
	  if (f.type == 'screamer')
	    add += "<span style='display:inline-block;margin-left:4px;padding:0 4px;border-radius:3px;background:#b000b0;color:#fff;font-size:10px;line-height:15px'>"+_("SCREAMER")+"</span>";
	  else if (f.type == 'blacklist')
	    add += "<span style='display:inline-block;margin-left:4px;padding:0 4px;border-radius:3px;background:#c00;color:#fff;font-size:10px;line-height:15px'>"+_("BLACKLIST")+"</span>";
	}

	if (add) { add = "<div style='float: right;'>"+add+"</div>"; }

        var note = f.note ? " <span class='unimportant' style='cursor:help' title='" + esc(f.note) + "'>[" + _("note") + "]</span>" : "";
        return add + (f.reason ? f.reason : "-") + note;
    };

    // Render one ban's attached post as a faithful imageboard post, headed by the ban
    // reason. The public feed never carries the real file, so a post that had one shows
    // "File Deleted"; staff who kept a copy see the thumbnail.
    var fmt_attached_post = function(f) {
      var s = f.snap;
      var name = (s.name && s.name !== '') ? esc(s.name) : _("Anonymous");
      var intro = "<input type='checkbox' disabled> ";
      if (s.subject && s.subject !== '') intro += "<span class='subject'>"+esc(s.subject)+"</span> ";
      intro += "<span class='name'>"+name+"</span>";
      if (s.trip && s.trip !== '') intro += "<span class='trip'>"+esc(s.trip)+"</span>";
      if (s.capcode && s.capcode !== '') intro += " <span class='capcode'>## "+esc(s.capcode)+"</span>";
      if (s.time) intro += " <time>"+strftime("%m/%d/%y (%a) %H:%M:%S", new Date((s.time|0)*1000), datelocale)+"</time>";
      intro += " <span class='post_no'>No.</span><span class='post_no'>"+(s.no|0)+"</span>";

      var fileblock = "";
      if (s.thumb) {
        fileblock = "<div class='files'><div class='file'><a href='"+esc(s.thumb)+"' target='_blank'><img class='post-image' src='"+esc(s.thumb)+"' alt='' style='max-width:120px;max-height:120px'></a></div></div>";
      } else if (s.had_file) {
        fileblock = "<div class='files'><div class='file'><span class='ban-file-deleted'>"+_("File")+"<br>"+_("Deleted")+"</span></div></div>";
      }

      var board = s.board ? ("<span class='unimportant'>/"+esc(s.board)+"/</span> ") : "";
      return "<div class='ban-attached'>"
           + "<p class='ban-attached-reason'><strong>"+(f.reason ? f.reason : "-")+"</strong></p>"
           + "<div class='post reply' id='ban_attached_"+(f.id|0)+"'>"
           + "<p class='intro'>"+board+intro+"</p>"
           + fileblock
           + "<div class='body'>"+(s.body || "")+"</div>"
           + "<br class='clear'>"
           + "</div></div>";
    };
    var fmt_board = function(f) {
        if (f.board) return "/"+esc(f.board)+"/";
	else return "<em>"+_("all")+"</em>";
    };

    // Public view (image-7 layout): Reason / Board / Length / Staff. No IP
    // column, a single Length column (how long the ban lasts), and the staff
    // field collapsed to System (system ban) or Mod (any moderator ban, whose
    // identity the JSON feed already anonymizes).
    var fmt_length = function(f) {
      if (!f.expires || f.expires == 0) return "<em>"+_("Permanent")+"</em>";
      var secs = (f.expires|0) - (f.created|0);
      if (secs <= 0) return "-";
      var d = Math.floor(secs/86400),
          h = Math.floor((secs%86400)/3600),
          m = Math.floor((secs%3600)/60),
          parts = [];
      if (d) parts.push(d + (d == 1 ? _(" day") : _(" days")));
      if (h) parts.push(h + (h == 1 ? _(" hour") : _(" hours")));
      if (m && !d) parts.push(m + (m == 1 ? _(" minute") : _(" minutes")));
      return parts.length ? parts.join(" ") : _("< 1 minute");
    };

    var columns;
    if (!inMod) {
      columns = {
        // Widths must sum to under 100% (leaving ~40px slack, like the mod
        // view) or the last column wraps onto a second row.
        reason: {name: _("Reason"), width: "calc(100% - 360px - 3 * 4px)", fmt: fmt_reason},
        board:  {name: _("Board"),  width: "80px",  fmt: fmt_board},
        length: {name: _("Length"), width: "140px", fmt: fmt_length},
        username: {name: _("Staff"), width: "100px", fmt: function(f) {
          return f.username ? _("Mod") : _("System");
        } }
      };
    } else {
      columns = {
      mask: {name: selall+_("IP address"), width: "320px", fmt: function(f) {
        var pre = "";
        if (inMod && f.access) {
          pre = "<input type='checkbox' class='unban'>";
        }

        if (inMod && f.single_addr && !f.masked) {
	  return pre+"<a href='?/IP/"+esc(f.mask)+"'>"+esc(f.mask)+"</a>";
	}
	return pre+esc(f.mask);
      } },
      reason: {name: _("Reason"), width: "calc(100% - 870px - 6 * 4px)", fmt: fmt_reason},
      board: {name: _("Board"), width: "60px", fmt: fmt_board},
      created: {name: _("Set"), width: "100px", fmt: function(f) {
        return ago(f.created) + _(" ago"); // in AGO form
      } },
      // duration?
      expires: {name: _("Expires"), width: "235px", fmt: function(f) {
	if (!f.expires || f.expires == 0) return "<em>"+_("never")+"</em>";
  var formattedDate = strftime("%m/%d/%Y (%a) %H:%M:%S", new Date((f.expires|0)*1000), datelocale);
  return formattedDate + ((f.expires < time()) ? "" : " <small>"+_("in ")+until(f.expires|0)+"</small>");
      } },
      username: {name: _("Staff"), width: "100px", fmt: function(f) {
	var pre='',suf='',un=esc(f.username);
	if (inMod && f.username && f.username != '?' && !f.vstaff) {
	  pre = "<a href='?/new_PM/"+esc(f.username)+"'>";
	  suf = "</a>";
	}
	if (!f.username) {
	  un = "<em>"+_("system")+"</em>";
	}
	return pre + un + suf;
      } },
      id: {
         name: (inMod)?_("Edit"):"&nbsp;", width: (inMod)?"35px":"0px", fmt: function(f) {
	 if (!inMod) return '';
	 return "<a href='?/edit_ban/"+(f.id|0)+"'>Edit</a>";
       } }
      };
    }

    lt = $("#banlist").longtable(columns, {}, t);

    $("#select-all").click(function(e) {
      var $this = $(this);
      $("input.unban").prop("checked", $this.prop("checked"));
      lt.get_data().forEach(function(v) { v.access && (selected[v.id] = $this.prop("checked")); });
      e.stopPropagation();
    });

    var filter = function(e) {
      if ($("#only_mine").prop("checked") && ($.inArray(e.board, my_boards) === -1)) return false;
      if ($("#only_not_expired").prop("checked") && e.expires && e.expires != 0 && e.expires < time()) return false;
      return true;
    };

    $("#only_mine, #only_not_expired").on("click input", function() {
      lt.set_filter(filter);
    });
    lt.set_filter(filter);

    // "Display all attached posts": build the rendered posts (below the table) on
    // first open, then toggle; scroll down to them when opening.
    var attached_built = false;
    $("#toggle-attached").on("click", function(e) {
      e.preventDefault();
      var $c = $("#attached-posts");
      if (!attached_built) {
        var html = "";
        t.forEach(function(f) { if (f.snap) html += fmt_attached_post(f); });
        $c.html(html !== "" ? html : "<p class='unimportant'>"+_("No bans have an attached post.")+"</p>");
        attached_built = true;
      }
      $c.toggle();
      $(this).text($c.is(":visible") ? _("Hide attached posts") : _("Display all attached posts"));
      if ($c.is(":visible") && $c[0] && $c[0].scrollIntoView) $c[0].scrollIntoView({ behavior: "smooth", block: "start" });
    });

    $(".banform").on("submit", function() { return false; });

    $("#unban").on("click", function() {
      if (confirm('Are you sure you want to unban the selected IPs?')) {
        $(".banform .hiddens").remove();
        $("<input type='hidden' name='unban' value='unban' class='hiddens'>").appendTo(".banform");
    
        $.each(selected, function(e) {
          $("<input type='hidden' name='ban_"+e+"' value='unban' class='hiddens'>").appendTo(".banform");
        });
    
        $(".banform").off("submit").submit();
      }
    });

    if (device_type == 'desktop') {
      // Stick topbar
      var stick_on = $(".banlist-opts").offset().top;
      var state = true;
      $(window).on("scroll resize", function() {
        if ($(window).scrollTop() > stick_on && state == true) {
  	  $("body").css("margin-top", $(".banlist-opts").height());
          $(".banlist-opts").addClass("boardlist top").detach().prependTo("body");
  	  $("#banlist tr:not(.row)").addClass("tblhead").detach().appendTo(".banlist-opts");
	  state = !state;
        }
        else if ($(window).scrollTop() < stick_on && state == false) {
	  $("body").css("margin-top", "auto");
          $(".banlist-opts").removeClass("boardlist top").detach().prependTo(".banform");
	  $(".tblhead").detach().prependTo("#banlist");
          state = !state;
        }
      });
    }
  });
}
