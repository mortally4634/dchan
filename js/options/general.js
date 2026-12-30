/*
 * options/general.js - general settings tab for options panel
 *
 * Copyright (c) 2014 Marcin Łabanowski <marcin@6irc.net>
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/options.js';
 *   $config['additional_javascript'][] = 'js/style-select.js';
 *   $config['additional_javascript'][] = 'js/options/general.js';
 */

+function(){

// Never exported. An import keeps the ones already here.
var PRIVATE = ['password', 'own_posts', 'sjtw:own'];

var tab = Options.add_tab("general", "home", _("General"));

$(function(){
  var stor = $("<div>"+_("Storage: ")+"</div>");
  stor.appendTo(tab.content);

  $("<button>"+_("Export")+"</button>").appendTo(stor).on("click", function() {
    var data = $.extend({}, localStorage);
    // Whoever has these can delete your posts, or tell which are yours.
    PRIVATE.forEach(function(key) { delete data[key]; });
    var str = JSON.stringify(data);

    $(".output").remove();
    $("<input type='text' class='output'>").appendTo(stor).val(str);
  });
  $("<button>"+_("Import")+"</button>").appendTo(stor).on("click", function() {
    var str = prompt(_("Paste your storage data. Only use data you exported yourself: it can contain scripts."));
    if (!str) return false;
    var obj;
    try { obj = JSON.parse(str); } catch (e) {}
    if (!obj || typeof obj !== 'object') {
      alert(_("That is not exported storage data."));
      return false;
    }

    PRIVATE.forEach(function(key) {
      if (!(key in obj) && localStorage[key] !== undefined) obj[key] = localStorage[key];
    });
    localStorage.clear();
    for (var i in obj) {
      localStorage[i] = obj[i];
    }

    document.location.reload();
  });
  $("<button>"+_("Erase")+"</button>").appendTo(stor).on("click", function() {
    if (confirm(_("Are you sure you want to erase your storage? This involves your hidden threads, watched threads, post password and many more."))) {
      localStorage.clear();
      document.location.reload();
    }
  });


  $("#style-select").detach().css({float:"none","margin-bottom":0}).appendTo(tab.content);
});

}();
