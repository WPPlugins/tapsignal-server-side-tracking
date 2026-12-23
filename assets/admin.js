(function () {
  'use strict';

  var open = document.getElementById('thesocialtap-disconnect');
  var confirmBox = document.getElementById('thesocialtap-disconnect-confirm');
  var cancel = document.getElementById('thesocialtap-disconnect-cancel');
  if (!open || !confirmBox || !cancel) return;

  open.addEventListener('click', function () { confirmBox.hidden = false; });
  cancel.addEventListener('click', function () { confirmBox.hidden = true; });
})();
