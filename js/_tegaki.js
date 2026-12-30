
window.tegaki_integration = (function(){
	"use strict";
	
	var tegaki_integration = {};
	
	tegaki_integration.settings = new script_settings('wpaint');
	tegaki_integration.height = tegaki_integration.settings.get("height", 250);
	tegaki_integration.width = tegaki_integration.settings.get("width", 500);
	
	$('<link class="wpaintcss" rel="stylesheet" href="'+configRoot+'stylesheets/tegaki/tegaki.css" />').appendTo($("head"));
	function canvasToFile(canvas, fileName) {
		let dataURL = canvas.toDataURL('image/png');
	
		let arr = dataURL.split(','), mime = arr[0].match(/:(.*?);/)[1],
			bstr = atob(arr[1]), n = bstr.length, u8arr = new Uint8Array(n);
		while(n--){
			u8arr[n] = bstr.charCodeAt(n);
		}
		let blob = new Blob([u8arr], {type:mime});
	
		let file = new File([blob], fileName, {type: "image/png"});
	
		return file;
	}
	// Browsers that resist fingerprinting hand back noise instead of the picture, so a finished
	// drawing would be ruined. Checked on a small canvas, and only when someone opens the tool.
	function canvasIsScrambled() {
		try {
			let c = document.createElement('canvas');
			c.width = c.height = 16;
			let x = c.getContext('2d');
			// Many colours, because some browsers leave a single-colour picture alone.
			for (let i = 0; i < 256; i++) {
				x.fillStyle = 'rgb(' + i + ',' + (255 - i) + ',' + (i * 7 % 256) + ')';
				x.fillRect(i % 16, i >> 4, 1, 1);
			}
			let d = x.getImageData(0, 0, 16, 16).data;
			for (let i = 0; i < 256; i++)
				// Some browsers only shift a colour by one step, which nobody can see.
				if (Math.abs(d[i*4] - i) > 8 || Math.abs(d[i*4+1] - 255 + i) > 8 || Math.abs(d[i*4+2] - i * 7 % 256) > 8 || d[i*4+3] < 247) return true;
			return false;
		} catch (e) {
			return true;
		}
	}
	tegaki_integration.show = function () {
		if (canvasIsScrambled() && !confirm(_("Your browser scrambles pictures drawn on a page, so your drawing would come out as noise. To draw here, allow canvas access for this site and reload the page.") + "\n\n" + _("Open the drawing tool anyway?")))
			return;
		Tegaki.open({
			// when the user clicks on Finish
			onDone: function() {
			  // Tegaki.flatten() returns a <canvas>
			  var canv = Tegaki.flatten();
			  window.addFile(canvasToFile(canv, "Tegaki.png"));
			},
			
  			onCancel: function() { console.log('Closing...')},
			// initial canvas size
			width: 400,
			height: 400
		  });
	}
	
	return tegaki_integration;
	})();
	