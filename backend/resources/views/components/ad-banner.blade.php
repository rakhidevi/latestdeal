@props(['format' => 'auto', 'slot' => ''])

@php
    $adClientId = config('services.google.adsense_id');
    $shouldRenderAds = app()->environment('production') && !empty($adClientId) && !empty($slot);

    $adSlotId = "1289514018";
    $adFormat = $format;
    $layoutKey = null;

    if ($slot === 'home-bottom' || $slot === 'deal-bottom') {
        $adSlotId = "2022378278";
        $adFormat = "autorelaxed";
    } elseif ($slot === 'in-feed') {
        $adSlotId = "6839590681";
        $adFormat = "fluid";
        $layoutKey = "-7b+dy+4s-33-8p";
    }

    $filledSpacing = $slot === 'in-feed' ? '1rem 0' : ($format === 'vertical' ? '0' : '1.5rem 0');
@endphp

@if($shouldRenderAds)
<div class="ld-ad-wrap w-full flex justify-center items-center"
     data-filled-margin="{{ $filledSpacing }}"
     style="height:0;max-height:0;margin:0;padding:0;overflow:hidden;opacity:0;transition:opacity 0.2s ease;">
    <ins class="adsbygoogle"
         style="display:block;width:100%"
         @if($layoutKey) data-ad-layout-key="{{ $layoutKey }}" @endif
         data-ad-client="{{ $adClientId }}"
         data-ad-slot="{{ $adSlotId }}"
         data-ad-format="{{ $adFormat }}"
         @if($adFormat !== 'autorelaxed') data-full-width-responsive="true" @endif></ins>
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

            function reveal() {
                wrap.style.height = 'auto';
                wrap.style.maxHeight = 'none';
                wrap.style.overflow = 'visible';
                wrap.style.margin = wrap.dataset.filledMargin || '1.5rem 0';
                wrap.style.opacity = '1';
            }

            function collapse() {
                wrap.remove();
            }

            function inspect() {
                var st = ins.getAttribute('data-ad-status');
                if (st === 'filled') {
                    reveal();
                    return true;
                }
                if (st === 'unfilled') {
                    collapse();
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
                        collapse();
                    }
                }
                setTimeout(function() {
                    if (!inspect() && !ins.querySelector('iframe')) {
                        obs.disconnect();
                        collapse();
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
