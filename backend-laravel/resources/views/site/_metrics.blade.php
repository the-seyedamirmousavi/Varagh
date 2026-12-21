<script>
(() => {
  if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl || !navigator.sendBeacon) return;
  const host = document.referrer ? new URL(document.referrer).hostname : '';
  const domain = name => host === name || host.endsWith('.' + name);
  const source = !host ? 'Direct' : host === location.hostname ? 'Unknown' : domain('gemini.google.com') ? 'Gemini'
    : /(^|\.)google\.(com|[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})$/.test(host) ? 'Google'
    : domain('bing.com') ? 'Bing' : domain('chatgpt.com') || domain('chat.openai.com') ? 'ChatGPT'
    : domain('perplexity.ai') ? 'Perplexity'
    : ['instagram.com','t.me','linkedin.com','facebook.com','x.com','twitter.com','youtube.com'].some(domain) ? 'Social' : 'Unknown';
  const send = event => navigator.sendBeacon('/site-events', new URLSearchParams({
    _token: @json(csrf_token()), event, source
  }));
  send('page_view');
  @if(isset($book)) send('book_view'); @endif
  @if(!empty($q)) send('search'); @endif
  document.addEventListener('click', e => {
    const link = e.target.closest('a');
    if (!link) return;
    if (link.matches('.book')) send('book_click');
    if (link.hasAttribute('data-download')) send('app_download_click');
  });
})();
</script>
