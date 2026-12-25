@props(['type' => 'horizontal'])

@php
    $adClientId = config('services.google.adsense_id');
    $shouldRenderAds = app()->environment('production') && !empty($adClientId);
@endphp

@if($shouldRenderAds)
<div {{ $attributes->merge(['class' => 'ld-ad-wrap w-full flex justify-center overflow-hidden']) }}
     style="height:0;max-height:0;margin:0;padding:0;overflow:hidden;opacity:0;transition:opacity 0.2s ease;">
    <ins class="adsbygoogle"
         style="display:block;width:100%"
         data-ad-client="{{ $adClientId }}"
         data-ad-slot="1289514018"
         data-ad-format="auto"
         data-full-width-responsive="true"></ins>
    <script>
        (function() {
            var script = document.currentScript;
            var ins = script && script.previousElementSibling;
            var wrap = ins && ins.parentElement;
            if (!ins || !wrap) return;

            var host = window.location.hostname || '';
            if (host === 'localhost' || host === '127.0.0.1' || host === '::1') {
                wrap.remove();
                return;
            }

            function inspect() {
                var st = ins.getAttribute('data-ad-status');
                if (st === 'filled') {
                    wrap.style.height = 'auto';
                    wrap.style.maxHeight = 'none';
                    wrap.style.overflow = 'visible';
                    wrap.style.margin = '1rem 0';
                    wrap.style.opacity = '1';
                    return true;
                }
                if (st === 'unfilled') {
                    wrap.remove();
                    return true;
                }
                return false;
            }

            var obs = new MutationObserver(function() {
                if (inspect()) obs.disconnect();
            });
            obs.observe(ins, { attributes: true, attributeFilter: ['data-ad-status'] });

            function safePush() {
                if (!ins.isConnected || ins.dataset.adsbygoogleStatus) return;
                if (ins.offsetWidth > 0 && wrap.offsetWidth > 0) {
                    try {
                        (window.adsbygoogle = window.adsbygoogle || []).push({});
                    } catch (e) {
                        wrap.remove();
                    }
                }
                setTimeout(function() {
                    if (!inspect() && !ins.querySelector('iframe')) {
                        obs.disconnect();
                        wrap.remove();
                    }
                }, 4000);
            }

            if (document.readyState === 'complete') {
                requestAnimationFrame(safePush);
            } else {
                window.addEventListener('load', function() { requestAnimationFrame(safePush); }, { once: true });
            }
        })();
    </script>
</div>
@endif
