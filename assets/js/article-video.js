/*
 * Click-to-play fallback for generated articles on themes that do not ship
 * the LISUN detail-shared.js handler. The LISUN news template keeps using
 * its own handler; never attach a second player to that container.
 */
(function ($) {
    $(function () {
        $(document).on('click', '.lisun-ai-article .video[data-url]', function (event) {
            var $video = $(this);
            if ($video.closest('.news_detail_tabs').length) {
                return;
            }
            var source = $video.attr('data-url');
            if (!source || !/^https:\/\/(?:www\.)?youtube(?:-nocookie)?\.com\/embed\//i.test(source)) {
                return;
            }
            event.preventDefault();
            $video.css({ position: 'relative', width: '100%', aspectRatio: '16 / 9' });
            $video.empty().append(
                '<iframe src="' + source + '" style="display:block;width:100%;height:100%;border:0;" frameborder="0"' +
                ' allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"' +
                ' allowfullscreen playsinline webkit-playsinline></iframe>'
            );
            $video.removeClass('video').addClass('video-playing');
        });
    });
})(jQuery);
