@php
    $home = route('site.home');
    $org = ['@type'=>'Organization','@id'=>$home.'#organization','name'=>'ورق','alternateName'=>'Varagh','url'=>$home];
    $graph = [$org, ['@type'=>'WebSite','@id'=>$home.'#website','name'=>'ورق','url'=>$home,
        'inLanguage'=>'fa','publisher'=>['@id'=>$org['@id']]]];
    if (request()->routeIs('site.home','site.download')) {
        $graph[] = ['@type'=>'SoftwareApplication','@id'=>$home.'#app','name'=>'ورق','alternateName'=>'Varagh',
            'operatingSystem'=>'Android','applicationCategory'=>'EducationalApplication','downloadUrl'=>$downloadUrl,
            'publisher'=>['@id'=>$org['@id']]];
    }
    $trail = [$home=>'ورق'];
    if (request()->routeIs('site.books','site.book')) $trail[route('site.books')] = 'کتاب‌ها';
    if (request()->routeIs('site.download')) $trail[$canonical] = 'دانلود ورق';
    if (isset($category)) $trail[$canonical] = $category['nameFa'] ?: $category['nameEn'];
    if (isset($book)) {
        $trail[$canonical] = $book['title'];
        $work = ['@type'=>'Book','@id'=>$canonical.'#book','url'=>$canonical,'name'=>$book['title'],
            'inLanguage'=>$book['language'],'isAccessibleForFree'=>($book['access'] ?? '') === 'FREE'];
        if (!empty($book['author'])) {
            $authorId = !empty($book['authorId']) ? $home.'#author-'.$book['authorId'] : $canonical.'#author';
            $work['author'] = ['@type'=>'Person','@id'=>$authorId,'name'=>$book['author']];
        }
        if (!empty($book['description'])) $work['description'] = strip_tags($book['description']);
        if (!empty($book['coverUrl'])) $work['image'] = $book['coverUrl'];
        if ($book['hasPdf']) $work['bookFormat'] = 'https://schema.org/EBook';
        if ($book['hasAudiobook']) $work['workExample'][] = ['@type'=>'Audiobook','name'=>$book['title']];
        $graph[] = $work;
        foreach ($book['editions'] ?? [] as $edition) {
            if ($edition['original']) continue;
            $graph[] = array_filter(['@type'=>'Book','@id'=>$canonical.'#edition-'.$edition['language'],
                'name'=>$edition['title'],'inLanguage'=>$edition['language'],'bookFormat'=>'https://schema.org/EBook',
                'image'=>$edition['coverUrl'] ?? null,'translationOfWork'=>['@id'=>$work['@id']]]);
        }
    }
    $crumbs = [];
    foreach ($trail as $url=>$name) $crumbs[] = ['@type'=>'ListItem','position'=>count($crumbs)+1,'name'=>$name,'item'=>$url];
    if (count($crumbs)>1) $graph[] = ['@type'=>'BreadcrumbList','itemListElement'=>$crumbs];
    $links = [];
    foreach ($books ?? $related ?? array_merge($featured ?? [],$recent ?? []) as $item) {
        if (isset($links[$item['id']])) continue;
        $links[$item['id']] = ['@type'=>'ListItem','position'=>count($links)+1,'name'=>$item['title'],'url'=>route('site.book',$item['id'])];
    }
    if ($links) $graph[] = ['@type'=>'ItemList','itemListElement'=>array_values($links)];
@endphp
<script type="application/ld+json">{!! json_encode(['@context'=>'https://schema.org','@graph'=>$graph], JSON_HEX_TAG|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) !!}</script>
