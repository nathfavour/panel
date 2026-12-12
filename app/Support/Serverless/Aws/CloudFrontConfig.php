<?php

namespace App\Support\Serverless\Aws;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * CloudFront distribution configs as the API takes them: XML whose elements
 * must come in the order CloudFront's schema lists them. New ones are built
 * whole; later changes (the folder a deploy serves from, custom domains and
 * their certificate, error pages) edit the config CloudFront hands back, so
 * nothing else in it changes.
 */
final class CloudFrontConfig
{
    public const string NS = 'http://cloudfront.amazonaws.com/doc/2020-05-31/';

    /** AWS's managed policies. */
    public const string CACHING_OPTIMIZED = '658327ea-f89d-4fab-a63d-7e88639e58f6';

    public const string CACHING_DISABLED = '4135ea2d-6df8-44a3-9df3-4b5a84be39ad';

    public const string ALL_VIEWER_EXCEPT_HOST = 'b689b0a8-53d0-40ab-baf2-68738e2966ac';

    private const string ALL_METHODS = '<AllowedMethods><Quantity>7</Quantity><Items><Method>GET</Method><Method>HEAD</Method><Method>OPTIONS</Method><Method>PUT</Method><Method>POST</Method><Method>PATCH</Method><Method>DELETE</Method></Items><CachedMethods><Quantity>2</Quantity><Items><Method>GET</Method><Method>HEAD</Method></Items></CachedMethods></AllowedMethods>';

    private const string READ_METHODS = '<AllowedMethods><Quantity>2</Quantity><Items><Method>GET</Method><Method>HEAD</Method></Items><CachedMethods><Quantity>2</Quantity><Items><Method>GET</Method><Method>HEAD</Method></Items></CachedMethods></AllowedMethods>';

    private const string NO_SIGNERS = '<TrustedSigners><Enabled>false</Enabled><Quantity>0</Quantity></TrustedSigners><TrustedKeyGroups><Enabled>false</Enabled><Quantity>0</Quantity></TrustedKeyGroups>';

    /** A distribution for a static site in S3, read through an origin access control. */
    public static function staticSite(string $reference, string $comment, string $bucket, string $region, string $originPath, string $oacId, bool $spa, bool $has404): string
    {
        $origin = '<Origin><Id>site</Id><DomainName>'.AwsApi::x($bucket.'.s3.'.$region.'.amazonaws.com').'</DomainName>'
            .'<OriginPath>'.AwsApi::x($originPath).'</OriginPath><CustomHeaders><Quantity>0</Quantity></CustomHeaders>'
            .'<S3OriginConfig><OriginAccessIdentity></OriginAccessIdentity></S3OriginConfig>'
            .'<ConnectionAttempts>3</ConnectionAttempts><ConnectionTimeout>10</ConnectionTimeout>'
            .'<OriginAccessControlId>'.AwsApi::x($oacId).'</OriginAccessControlId></Origin>';
        $behaviour = '<DefaultCacheBehavior><TargetOriginId>site</TargetOriginId>'.self::NO_SIGNERS
            .'<ViewerProtocolPolicy>redirect-to-https</ViewerProtocolPolicy>'.self::READ_METHODS
            .'<SmoothStreaming>false</SmoothStreaming><Compress>true</Compress>'
            .'<LambdaFunctionAssociations><Quantity>0</Quantity></LambdaFunctionAssociations>'
            .'<FunctionAssociations><Quantity>0</Quantity></FunctionAssociations>'
            .'<FieldLevelEncryptionId></FieldLevelEncryptionId>'
            .'<CachePolicyId>'.self::CACHING_OPTIMIZED.'</CachePolicyId></DefaultCacheBehavior>';

        return self::distribution($reference, $comment, 'index.html', $origin, $behaviour, '<CacheBehaviors><Quantity>0</Quantity></CacheBehaviors>', self::errorPages($spa, $has404));
    }

    /**
     * A distribution in front of a Lambda function URL: nothing cached but
     * Next.js's own hashed files, every method passed on, and the viewer's
     * host handed over as X-Forwarded-Host by a CloudFront Function.
     */
    public static function lambdaApp(string $reference, string $comment, string $functionUrlHost, string $hostFunctionArn): string
    {
        $origin = '<Origin><Id>app</Id><DomainName>'.AwsApi::x($functionUrlHost).'</DomainName><OriginPath></OriginPath>'
            .'<CustomHeaders><Quantity>0</Quantity></CustomHeaders>'
            .'<CustomOriginConfig><HTTPPort>80</HTTPPort><HTTPSPort>443</HTTPSPort><OriginProtocolPolicy>https-only</OriginProtocolPolicy>'
            .'<OriginSslProtocols><Quantity>1</Quantity><Items><SslProtocol>TLSv1.2</SslProtocol></Items></OriginSslProtocols>'
            .'<OriginReadTimeout>30</OriginReadTimeout><OriginKeepaliveTimeout>5</OriginKeepaliveTimeout></CustomOriginConfig>'
            .'<ConnectionAttempts>3</ConnectionAttempts><ConnectionTimeout>10</ConnectionTimeout></Origin>';
        $functions = '<FunctionAssociations><Quantity>1</Quantity><Items><FunctionAssociation><FunctionARN>'.AwsApi::x($hostFunctionArn)
            .'</FunctionARN><EventType>viewer-request</EventType></FunctionAssociation></Items></FunctionAssociations>';
        $behaviour = '<DefaultCacheBehavior><TargetOriginId>app</TargetOriginId>'.self::NO_SIGNERS
            .'<ViewerProtocolPolicy>redirect-to-https</ViewerProtocolPolicy>'.self::ALL_METHODS
            .'<SmoothStreaming>false</SmoothStreaming><Compress>true</Compress>'
            .'<LambdaFunctionAssociations><Quantity>0</Quantity></LambdaFunctionAssociations>'.$functions
            .'<FieldLevelEncryptionId></FieldLevelEncryptionId>'
            .'<CachePolicyId>'.self::CACHING_DISABLED.'</CachePolicyId>'
            .'<OriginRequestPolicyId>'.self::ALL_VIEWER_EXCEPT_HOST.'</OriginRequestPolicyId></DefaultCacheBehavior>';
        $static = '<CacheBehaviors><Quantity>1</Quantity><Items><CacheBehavior><PathPattern>/_next/static/*</PathPattern><TargetOriginId>app</TargetOriginId>'
            .self::NO_SIGNERS.'<ViewerProtocolPolicy>redirect-to-https</ViewerProtocolPolicy>'.self::READ_METHODS
            .'<SmoothStreaming>false</SmoothStreaming><Compress>true</Compress>'
            .'<LambdaFunctionAssociations><Quantity>0</Quantity></LambdaFunctionAssociations>'
            .'<FunctionAssociations><Quantity>0</Quantity></FunctionAssociations>'
            .'<FieldLevelEncryptionId></FieldLevelEncryptionId>'
            .'<CachePolicyId>'.self::CACHING_OPTIMIZED.'</CachePolicyId></CacheBehavior></Items></CacheBehaviors>';

        return self::distribution($reference, $comment, '', $origin, $behaviour, $static, '<CustomErrorResponses><Quantity>0</Quantity></CustomErrorResponses>');
    }

    public static function originAccessControl(string $name): string
    {
        return '<OriginAccessControlConfig xmlns="'.self::NS.'"><Name>'.AwsApi::x($name).'</Name>'
            .'<Description>ServerOS: lets CloudFront read this app’s bucket</Description>'
            .'<SigningProtocol>sigv4</SigningProtocol><SigningBehavior>always</SigningBehavior>'
            .'<OriginAccessControlOriginType>s3</OriginAccessControlOriginType></OriginAccessControlConfig>';
    }

    public static function function(string $name, string $code): string
    {
        return '<CreateFunctionRequest xmlns="'.self::NS.'"><Name>'.AwsApi::x($name).'</Name>'
            .'<FunctionConfig><Comment>ServerOS: passes the host a visitor asked for to the app</Comment><Runtime>cloudfront-js-2.0</Runtime></FunctionConfig>'
            .'<FunctionCode>'.base64_encode($code).'</FunctionCode></CreateFunctionRequest>';
    }

    /** @param  list<string>  $paths */
    public static function invalidation(array $paths, string $reference): string
    {
        $items = implode('', array_map(fn (string $p) => '<Path>'.AwsApi::x($p).'</Path>', $paths));

        return '<InvalidationBatch xmlns="'.self::NS.'"><Paths><Quantity>'.count($paths).'</Quantity><Items>'.$items.'</Items></Paths>'
            .'<CallerReference>'.AwsApi::x($reference).'</CallerReference></InvalidationBatch>';
    }

    /** The config CloudFront handed back, serving a deploy's folder (and its error pages) instead. */
    public static function withOriginPath(string $config, string $originPath, ?bool $spa = null, ?bool $has404 = null): string
    {
        $dom = self::load($config);
        $xp = self::xpath($dom);
        $path = self::first($xp, '/cf:DistributionConfig/cf:Origins/cf:Items/cf:Origin/cf:OriginPath');
        if ($path === null) {
            throw new RuntimeException('The distribution has no origin to point at a deploy.');
        }
        $path->textContent = $originPath;
        if ($spa !== null && $has404 !== null) {
            self::replace($dom, $xp, 'CustomErrorResponses', self::errorPages($spa, $has404));
        }

        return (string) $dom->saveXML();
    }

    /**
     * The config with exactly these custom domains, on this certificate (or
     * CloudFront's own when there are none).
     *
     * @param  list<string>  $aliases
     */
    public static function withDomains(string $config, array $aliases, ?string $certificateArn): string
    {
        $dom = self::load($config);
        $xp = self::xpath($dom);
        $items = implode('', array_map(fn (string $a) => '<CNAME>'.AwsApi::x($a).'</CNAME>', $aliases));
        self::replace($dom, $xp, 'Aliases', '<Aliases><Quantity>'.count($aliases).'</Quantity>'.($aliases === [] ? '' : '<Items>'.$items.'</Items>').'</Aliases>');
        self::replace($dom, $xp, 'ViewerCertificate', $aliases === [] || $certificateArn === null
            ? '<ViewerCertificate><CloudFrontDefaultCertificate>true</CloudFrontDefaultCertificate></ViewerCertificate>'
            : '<ViewerCertificate><ACMCertificateArn>'.AwsApi::x($certificateArn).'</ACMCertificateArn><SSLSupportMethod>sni-only</SSLSupportMethod><MinimumProtocolVersion>TLSv1.2_2021</MinimumProtocolVersion></ViewerCertificate>');

        return (string) $dom->saveXML();
    }

    public static function disabled(string $config): string
    {
        $dom = self::load($config);
        $xp = self::xpath($dom);
        $enabled = self::first($xp, '/cf:DistributionConfig/cf:Enabled');
        if ($enabled !== null) {
            $enabled->textContent = 'false';
        }

        return (string) $dom->saveXML();
    }

    public static function originPath(string $config): ?string
    {
        $dom = self::load($config);

        return self::first(self::xpath($dom), '/cf:DistributionConfig/cf:Origins/cf:Items/cf:Origin/cf:OriginPath')?->textContent;
    }

    /** @return list<string> */
    public static function aliases(string $config): array
    {
        $dom = self::load($config);
        $out = [];
        foreach (self::xpath($dom)->query('/cf:DistributionConfig/cf:Aliases/cf:Items/cf:CNAME') ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node->textContent;
            }
        }

        return $out;
    }

    private static function distribution(string $reference, string $comment, string $root, string $origin, string $behaviour, string $behaviours, string $errors): string
    {
        return '<DistributionConfig xmlns="'.self::NS.'">'
            .'<CallerReference>'.AwsApi::x($reference).'</CallerReference>'
            .'<Aliases><Quantity>0</Quantity></Aliases>'
            .'<DefaultRootObject>'.AwsApi::x($root).'</DefaultRootObject>'
            .'<Origins><Quantity>1</Quantity><Items>'.$origin.'</Items></Origins>'
            .$behaviour.$behaviours.$errors
            .'<Comment>'.AwsApi::x(mb_substr($comment, 0, 120)).'</Comment>'
            .'<PriceClass>PriceClass_All</PriceClass><Enabled>true</Enabled>'
            .'<ViewerCertificate><CloudFrontDefaultCertificate>true</CloudFrontDefaultCertificate></ViewerCertificate>'
            .'<Restrictions><GeoRestriction><RestrictionType>none</RestrictionType><Quantity>0</Quantity></GeoRestriction></Restrictions>'
            .'<HttpVersion>http2and3</HttpVersion><IsIPV6Enabled>true</IsIPV6Enabled>'
            .'</DistributionConfig>';
    }

    /**
     * S3 answers 403 for a file that isn't there when CloudFront can't list
     * the bucket: a single-page app gets its index.html, a site with a
     * 404.html gets that, with a 404.
     */
    private static function errorPages(bool $spa, bool $has404): string
    {
        $page = match (true) {
            $spa => ['/index.html', '200'],
            $has404 => ['/404.html', '404'],
            default => null,
        };
        if ($page === null) {
            return '<CustomErrorResponses><Quantity>0</Quantity></CustomErrorResponses>';
        }
        $one = fn (string $code) => '<CustomErrorResponse><ErrorCode>'.$code.'</ErrorCode><ResponsePagePath>'.$page[0].'</ResponsePagePath><ResponseCode>'.$page[1].'</ResponseCode><ErrorCachingMinTTL>10</ErrorCachingMinTTL></CustomErrorResponse>';

        return '<CustomErrorResponses><Quantity>2</Quantity><Items>'.$one('403').$one('404').'</Items></CustomErrorResponses>';
    }

    private static function load(string $xml): DOMDocument
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = false;
        $errors = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($errors);
        if (! $loaded || $dom->documentElement?->localName !== 'DistributionConfig') {
            throw new RuntimeException('CloudFront sent back a distribution config ServerOS can’t read.');
        }

        return $dom;
    }

    private static function first(DOMXPath $xp, string $path): ?DOMElement
    {
        $node = ($xp->query($path) ?: null)?->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private static function xpath(DOMDocument $dom): DOMXPath
    {
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('cf', self::NS);

        return $xp;
    }

    /** Swaps one top-level element of the config for new XML, in the same place. */
    private static function replace(DOMDocument $dom, DOMXPath $xp, string $name, string $xml): void
    {
        $old = self::first($xp, '/cf:DistributionConfig/cf:'.$name);
        $fragment = new DOMDocument;
        $fragment->loadXML('<w xmlns="'.self::NS.'">'.$xml.'</w>');
        $new = $dom->importNode($fragment->documentElement->firstChild, true);
        if ($old !== null) {
            $old->parentNode?->replaceChild($new, $old);
        } else {
            $dom->documentElement?->appendChild($new);
        }
    }
}
