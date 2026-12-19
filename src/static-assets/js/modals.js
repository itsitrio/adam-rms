/*
 * Moves a Bootstrap modal to the end of <body> while it is open, and puts it back where it was once it has closed.
 *
 * A modal is position: fixed and its backdrop is added to <body>. Many pages write a modal next to the table row or
 * card it edits, inside an element that scrolls (such as .table-responsive). There, iOS Safari can draw the modal
 * beneath its backdrop, so on an iPhone the page dims and nothing in the modal can be tapped. Bootstrap's
 * documentation advises keeping modals at the top level of the document; this does that for every modal.
 *
 * It's put back on close so that a page's scripts, which may look for a modal near the content it belongs to or
 * replace that content, find the page as it was written. A modal inside another modal (such as a text editor's
 * dialogs) is left where it is, as its parent modal is already at the top level.
 */
(function ($) {
	if (!$) return;
	$(document).on("show.bs.modal", ".modal", function (event) {
		if (event.target !== this || this.parentNode === document.body || $(this).parent().closest(".modal").length) return;
		if (!this._modalPlaceholder) {
			this._modalPlaceholder = document.createComment("modal");
			this.parentNode.insertBefore(this._modalPlaceholder, this);
		}
		document.body.appendChild(this);
	});
	$(document).on("hidden.bs.modal", ".modal", function (event) {
		var placeholder = this._modalPlaceholder;
		if (event.target !== this || !placeholder) return;
		this._modalPlaceholder = null;
		// If the page replaced the content the modal was in while it was open, it goes with that content, as it would have
		placeholder.parentNode ? placeholder.parentNode.replaceChild(this, placeholder) : $(this).remove();
	});
})(window.jQuery);
