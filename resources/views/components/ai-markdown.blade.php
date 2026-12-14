<div {{ $attributes->class('leading-6 wrap-anywhere
    [&>:first-child]:mt-0 [&>:last-child]:mb-0
    [&_:is(p,ul,ol,pre,table,blockquote)]:my-2
    [&_ul]:list-disc [&_ol]:list-decimal [&_:is(ul,ol)]:ps-5 [&_li]:my-0.5
    [&_:is(h1,h2,h3,h4)]:mt-3 [&_:is(h1,h2,h3,h4)]:mb-1.5
    [&_:is(h1,h2,h3,h4)]:font-bold [&_:is(h1,h2,h3,h4)]:leading-[1.4]
    [&_h1]:text-[1.125rem] [&_h2]:text-[1.05rem] [&_:is(h3,h4)]:text-[0.95rem]
    [&_a]:text-primary [&_a]:underline
    [&_code]:rounded-md [&_code]:bg-base-content/10 [&_code]:px-[0.3rem] [&_code]:py-[0.05rem]
    [&_code]:text-[0.85em] [&_code]:[direction:ltr] [&_code]:[unicode-bidi:isolate]
    [&_pre]:overflow-x-auto [&_pre]:rounded-xl [&_pre]:bg-base-content/8 [&_pre]:p-3
    [&_pre]:[direction:ltr] [&_pre]:text-left [&_pre_code]:bg-transparent [&_pre_code]:p-0
    [&_blockquote]:border-s-[3px] [&_blockquote]:border-base-300 [&_blockquote]:ps-3 [&_blockquote]:opacity-85
    [&_hr]:my-3 [&_hr]:border-base-300
    [&_table]:block [&_table]:max-w-full [&_table]:overflow-x-auto [&_table]:border-collapse [&_table]:text-[0.85em]
    [&_:is(th,td)]:border [&_:is(th,td)]:border-base-300
    [&_:is(th,td)]:px-[0.6rem] [&_:is(th,td)]:py-[0.3rem] [&_:is(th,td)]:text-start
    [&_th]:bg-base-content/6 [&_th]:font-bold') }}>
    {{ $slot }}
</div>
