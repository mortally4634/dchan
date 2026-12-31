<?php
  require_once 'inc/bootstrap.php';
  checkBan();
  imgboard_listed_screamer();

  //If the user is not banned, show the "not banned" page.
  // no shit nigga 
  die(
    Element('page.html', array(
      'title' => _('Not banned!'),
      'config' => $config,
      'nojavascript' => true,
      'body' => Element('notbanned.html', array()
    ))
  )); 
?>
