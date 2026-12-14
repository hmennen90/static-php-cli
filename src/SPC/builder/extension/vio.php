<?php

declare(strict_types=1);

namespace SPC\builder\extension;

use SPC\builder\Extension;
use SPC\store\FileSystem;
use SPC\util\CustomExt;
use SPC\util\SPCTarget;

#[CustomExt('vio')]
class vio extends Extension
{
    public function patchBeforeBuildconf(): bool
    {
        if (file_exists(SOURCE_PATH . '/php-src/ext/vio')) {
            return false;
        }
        FileSystem::copyDir(SOURCE_PATH . '/ext-vio', SOURCE_PATH . '/php-src/ext/vio');

        // Makefile.frag objects (VMA C++ wrapper, Metal .m) are only added to
        // shared_objects_vio which isn't used in static builds. We add sources
        // directly to PHP_NEW_EXTENSION and remove the Makefile.frag rules.
        // NOTE: VMA insertion must happen BEFORE vendor removal, because vendor
        // removal changes the trailing `\` to `,` after vio_vulkan.c.
        $configM4 = SOURCE_PATH . '/php-src/ext/vio/config.m4';
        $makefileFrag = SOURCE_PATH . '/php-src/ext/vio/Makefile.frag';

        // NOTE: php-vio config.m4 itself adds vio_vma_wrapper.cpp via
        // PHP_ADD_SOURCES_X since b6d7409 (2026-05-18, "build: link Metal +
        // VMA via PHP_ADD_SOURCES_X"). Patching it into PHP_NEW_EXTENSION
        // here as well would cause duplicate-symbol linker errors.
        // Only the Makefile.frag cleanup below stays - that block predates
        // the PHP_ADD_SOURCES_X migration.

        // Remove the VMA block from Makefile.frag to prevent duplicate rules
        if (file_exists($makefileFrag)) {
            $content = file_get_contents($makefileFrag);
            $content = preg_replace(
                '/^# VMA C\+\+.*?^endif\s*$/ms',
                '',
                $content
            );
            file_put_contents($makefileFrag, $content);
        }

        $hasGlfwExt = $this->builder->getExt('glfw') !== null;

        // Patch php-glfw's fontstash.h to make stb_truetype symbols static.
        // Without this, nanovg.c compiles stb_truetype with STBTT_DEF=extern and
        // custom allocator fons__tmpalloc. In a static build, the linker resolves
        // vio's stbtt_PackBegin calls to php-glfw's version, which dereferences
        // the alloc_context pointer (NULL from vio) causing a SIGSEGV crash.
        if ($hasGlfwExt) {
            // glfw's patchBeforeBuildconf copies sources to php-src/ext/glfw/,
            // so we must patch the copy, not the original in ext-glfw/.
            $fontstash = SOURCE_PATH . DIRECTORY_SEPARATOR . 'php-src' . DIRECTORY_SEPARATOR
                . 'ext' . DIRECTORY_SEPARATOR . 'glfw' . DIRECTORY_SEPARATOR . 'vendor'
                . DIRECTORY_SEPARATOR . 'nanovg' . DIRECTORY_SEPARATOR . 'src'
                . DIRECTORY_SEPARATOR . 'fontstash.h';
            if (file_exists($fontstash)) {
                // Normalize CRLF before matching — Windows sources may have \r\n
                $content = file_get_contents($fontstash);
                $content = str_replace("\r\n", "\n", $content);
                if (!str_contains($content, '#define STBTT_STATIC')) {
                    $content = str_replace(
                        "#define STB_TRUETYPE_IMPLEMENTATION\n",
                        "#define STB_TRUETYPE_IMPLEMENTATION\n#define STBTT_STATIC\n",
                        $content
                    );
                    file_put_contents($fontstash, $content);
                }
                logger()->info('[vio] Patched fontstash.h with STBTT_STATIC');
            } else {
                logger()->warning('[vio] fontstash.h not found at: ' . $fontstash);
            }
        }

        // Remove vio's bundled vendor sources that duplicate php-glfw's when both
        // extensions are built together. php-glfw compiles glad, stb_image, and
        // miniaudio inline in its own .c files (phpglfw_texture.c, phpglfw_audio.c,
        // etc.), so vio's separate _impl.c files cause duplicate symbols on Unix.
        // Windows MSVC handles duplicate symbols without error, so skip there.
        //
        // IMPORTANT: stb_truetype_impl.c must NOT be removed. php-glfw's
        // stb_truetype uses fons__tmpalloc (fontstash scratch buffer) instead of
        // malloc, so vio cannot share php-glfw's stbtt_PackBegin - calling it
        // with alloc_context=NULL causes a NULL-pointer dereference crash.
        // php-glfw's stb_truetype symbols are made static via STBTT_STATIC in
        // fontstash.h, so no duplicate symbol conflict occurs.
        if ($hasGlfwExt && file_exists($configM4)) {
            $m4Content = file_get_contents($configM4);
            // Remove vendor/* sources that duplicate php-glfw's (glad, stb_image,
            // stb_image_write, miniaudio) from PHP_NEW_EXTENSION. KEEP the ones
            // php-glfw does not provide and vio needs:
            //   - stb_truetype_impl.c : shared stbtt, made static via STBTT_STATIC
            //     (removing it crashes; see the fontstash patch above).
            //   - stb_rect_pack_impl.c + sheenbidi/Source/SheenBidi.c : referenced
            //     by vio_text_shape.c once --with-harfbuzz enables shaping. php-glfw
            //     exports neither (the symbols link as UNDEFINED, not duplicate),
            //     so keeping them is safe and required — without it the static
            //     micro link fails with undefined stbrp_*/SB* on Linux+macOS.
            // Matches: " \<newline><whitespace>vendor/path" - whitespace-agnostic.
            $m4Content = preg_replace(
                '/ \\\\\n\s*vendor\/(?!stb\/stb_truetype_impl\.c)(?!stb\/stb_rect_pack_impl\.c)(?!sheenbidi\/Source\/SheenBidi\.c)[^,\s]+/',
                '',
                $m4Content
            );
            file_put_contents($configM4, $m4Content);
        }

        // Patch config.w32: normalize CRLF to LF, add VMA C++ wrapper,
        // re-assert PHP_GLFW / PHP_VULKAN inside vio's body (see comment
        // block before the str_replace below for full context).
        //
        // We deliberately do NOT replace the upstream GLFW/Vulkan detection
        // blocks themselves - that approach was fragile (node --check
        // accepted our heredoc output but cscript JScript rejected it with
        // "Expected ';'" at configure.js line 4286 col 11). The simpler
        // approach: leave detection logic upstream-pristine, just override
        // the input variables that --disable-all clobbers.
        $configW32 = SOURCE_PATH . '/php-src/ext/vio/config.w32';
        if (file_exists($configW32)) {
            $w32Content = file_get_contents($configW32);
            $w32Content = str_replace("\r\n", "\n", $w32Content);

            // VMA C++ wrapper: add to source list for Vulkan support.
            // php-vio >= 1.10.7 (commit e30c134 → 2bcef74) wires the wrapper
            // into vio_sources directly inside the Vulkan detection block,
            // so this str_replace would create a duplicate compile entry on
            // the same .cpp under MSVC's parallel build (/MP), which then
            // races on the .sbr lockfile and fails with "Permission denied".
            // Skip the patch if the wrapper is already declared anywhere in
            // config.w32 — this stays compatible with older php-vio versions.
            if ($this->builder->getLib('vulkan-headers') !== null
                && !str_contains($w32Content, 'vio_vma_wrapper.cpp')) {
                $w32Content = str_replace(
                    "        \"src\\\\backends\\\\vulkan\\\\vio_vulkan.c \" +\n",
                    "        \"src\\\\backends\\\\vulkan\\\\vio_vulkan.c \" +\n" .
                    "        \"src\\\\backends\\\\vulkan\\\\vio_vma_wrapper.cpp \" +\n",
                    $w32Content
                );
            }

            // Re-assert PHP_GLFW / PHP_VULKAN at the start of vio's body.
            //
            // PHP's win32 buildconf.js extracts ALL `ARG_(ENABLE|WITH)(...)`
            // calls via flat regex - including ones nested inside other
            // extensions' `if` blocks. ext-vulkan/config.w32 has a nested
            // `ARG_WITH("glfw", ..., "yes")` inside `if (PHP_VULKAN != "no")`,
            // so configure.js ends up with 3 registrations for "glfw":
            //   1. glfw ext   ARG_ENABLE("glfw", ..., "no")
            //   2. vio        ARG_WITH("glfw",   ..., "yes")
            //   3. vulkan ext ARG_WITH("glfw",   ..., "yes")  ← nested
            // The cmdline match loop in conf_process_args breaks on first
            // hit, so `--enable-glfw` marks #1 seen and `--with-glfw` marks
            // #2 seen - #3 stays unseen. spc passes `--disable-all`, which
            // forces every unseen entry to "no" in the post-cmdline default
            // loop, OVERWRITING the earlier PHP_GLFW="yes" writes via eval.
            // Same shape for PHP_VULKAN (vulkan ext's ARG_WITH("vulkan", "no")
            // stays unseen because vio's ARG_WITH("vulkan", "yes") matches
            // --with-vulkan first alphabetically).
            //
            // Reassigning PHP_GLFW / PHP_VULKAN inside vio's body bypasses
            // the disable-all damage. Vio's existing `if (PHP_X == "yes")`
            // detection blocks then reassign to PHP_PHP_BUILD as designed.
            $w32Content = str_replace(
                "if (PHP_VIO != \"no\") {\n",
                "if (PHP_VIO != \"no\") {\n" .
                "\n" .
                "    // spc patch: undo --disable-all damage to PHP_GLFW / PHP_VULKAN\n" .
                "    // (see static-php-cli vio.php patchBeforeBuildconf for full context)\n" .
                "    PHP_GLFW = \"yes\";\n" .
                "    PHP_VULKAN = \"yes\";\n",
                $w32Content
            );

            file_put_contents($configW32, $w32Content);
        }

        // VMA wrapper: on Windows, PHP uses config.w32.h not config.h, and HAVE_VULKAN
        // is defined via /D compiler flags. Patch the include to be platform-aware.
        // Also strip the `#ifdef HAVE_CONFIG_H` guard upstream added in v1.10.x —
        // PHP_NEW_EXTENSION's compile rule does not pass -DHAVE_CONFIG_H, so the
        // guarded include would be skipped, leaving HAVE_VULKAN undefined and the
        // whole .cpp empty (linker errors for vio_vma_create et al.).
        $vmaWrapper = SOURCE_PATH . '/php-src/ext/vio/src/backends/vulkan/vio_vma_wrapper.cpp';
        if (file_exists($vmaWrapper)) {
            $vmaContent = file_get_contents($vmaWrapper);
            $platformInclude = "#ifdef _WIN32\n#include \"config.w32.h\"\n#else\n#include \"config.h\"\n#endif";

            $guarded = "#ifdef HAVE_CONFIG_H\n#include \"config.h\"\n#endif";
            if (str_contains($vmaContent, $guarded)) {
                $vmaContent = str_replace($guarded, $platformInclude, $vmaContent);
                file_put_contents($vmaWrapper, $vmaContent);
            } elseif (str_contains($vmaContent, '#include "config.h"')) {
                $vmaContent = str_replace('#include "config.h"', $platformInclude, $vmaContent);
                file_put_contents($vmaWrapper, $vmaContent);
            }
        }

        // Metal: macOS only - compile .m as .c with ObjC flags injected later.
        if (PHP_OS_FAMILY === 'Darwin') {
            $metalSrc = SOURCE_PATH . '/php-src/ext/vio/src/backends/metal/vio_metal.m';
            $metalC = SOURCE_PATH . '/php-src/ext/vio/src/backends/metal/vio_metal.c';
            if (file_exists($metalSrc) && !file_exists($metalC)) {
                copy($metalSrc, $metalC);
            }

            // NOTE: php-vio config.m4 itself adds vio_metal.c via
            // PHP_ADD_SOURCES_X since b6d7409 (2026-05-18). Patching it into
            // PHP_NEW_EXTENSION here would cause duplicate-symbol linker
            // errors. Only the Makefile.frag cleanup stays - that block
            // predates the PHP_ADD_SOURCES_X migration.

            // Remove the Metal block from Makefile.frag to prevent a duplicate
            // rule for vio_metal.lo (config.m4 handles the build now).
            $makefileFrag = SOURCE_PATH . '/php-src/ext/vio/Makefile.frag';
            if (file_exists($makefileFrag)) {
                $content = file_get_contents($makefileFrag);
                $content = preg_replace(
                    '/^# Metal backend.*?^endif\s*$/ms',
                    '',
                    $content
                );
                file_put_contents($makefileFrag, $content);
            }
        }

        return true;
    }

    public function patchBeforeMake(): bool
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            return false;
        }

        // Patch the generated Makefile so the Metal .c file (copied from .m)
        // is compiled as Objective-C with ARC enabled.
        $makefile = SOURCE_PATH . '/php-src/Makefile';
        if (!file_exists($makefile)) {
            return false;
        }

        $content = file_get_contents($makefile);

        // The runtime is built with -Os (EXTRA_CFLAGS). vio's decode, upload and
        // image paths run 12-28 % slower that way (measured on an M5, macOS), so
        // its own objects get -O2; the last -O on the command line wins. iOS
        // keeps the size-optimised build.
        if (!SPCTarget::isIOS()) {
            $content = preg_replace('#-c\s+(\S+/ext/vio/\S+)#', '-O2 -c $1', $content, -1, $count);
            if ($count === 0) {
                throw new \RuntimeException('[vio] no compile rule for ext/vio found in the Makefile');
            }
            logger()->info("[vio] -O2 on {$count} compile rules");
        }

        // The Makefile expands $(abs_srcdir) to the full path, so match
        // any path ending with the Metal source file.
        $content = preg_replace(
            '#-c\s+(\S+/ext/vio/src/backends/metal/vio_metal\.c)#',
            '-x objective-c -fobjc-arc -c $1',
            $content
        );

        // iOS-only extra ObjC sources:
        //   - vio_ios.c is a thin shim that #include's vio_ios.m (UIView /
        //     CAMetalLayer / UITouch). Needs ObjC + ARC.
        //   - miniaudio_impl.c pulls in AVFoundation on iOS (it picks
        //     AVFoundation over CoreAudio when TARGET_OS_IPHONE=1).
        //     AVFoundation's headers contain @class/@protocol declarations
        //     that only parse under -x objective-c.
        if (SPCTarget::isIOS()) {
            $content = preg_replace(
                '#-c\s+(\S+/ext/vio/src/backends/ios/vio_ios\.c)#',
                '-x objective-c -fobjc-arc -c $1',
                $content
            );
            $content = preg_replace(
                '#-c\s+(\S+/ext/vio/vendor/miniaudio/miniaudio_impl\.c)#',
                '-x objective-c -fobjc-arc -c $1',
                $content
            );
        }

        file_put_contents($makefile, $content);

        return true;
    }

    public function patchBeforeConfigure(): bool
    {
        $extraLibs = [];
        if (SPCTarget::isIOS()) {
            // iOS: libc++ is in the SDK, no X11 / no -ldl / no -lpthread
            // separately (libc + libSystem cover them).
            $extraLibs[] = '-lc++';
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $extraLibs[] = '-lc++';
        } elseif (PHP_OS_FAMILY === 'Linux') {
            $extraLibs[] = '-lstdc++';
            // GPU drivers require dynamic linking
            putenv('SPC_NO_STATIC_LINK=1');
            // X11 dependencies (same as glfw)
            $extraLibs = array_merge($extraLibs, [
                '-lX11', '-lXrandr', '-lXinerama', '-lXcursor', '-lXi',
                '-lXext', '-lXfixes', '-lXrender', '-lxcb', '-lXau', '-lXdmcp',
            ]);
            $extraLibs[] = '-ldl';
            $extraLibs[] = '-lpthread';
            $extraLibs[] = '-lm';
        }

        $existing = getenv('SPC_EXTRA_LIBS') ?: '';
        foreach ($extraLibs as $lib) {
            if (!str_contains($existing, $lib)) {
                $existing .= ' ' . $lib;
            }
        }
        putenv('SPC_EXTRA_LIBS=' . trim($existing));

        return true;
    }

    public function getUnixConfigureArg(bool $shared = false): string
    {
        // iOS / iPadOS: skip the desktop window/GPU backends, keep the shader
        // compiler. config.m4 force-disables GLFW/Vulkan/FFmpeg when --with-ios
        // is passed and forces Metal on, so we only need to opt into the iOS
        // path and feed the cross-compiled shader libs.
        if (SPCTarget::isIOS()) {
            return '--enable-vio --with-ios'
                . ' --with-glslang=' . BUILD_ROOT_PATH
                . ' --with-spirv-cross=' . BUILD_ROOT_PATH
                . ' --without-glfw'
                . ' --without-ffmpeg'
                . ' --without-vulkan';
        }

        $args = '--enable-vio';
        $args .= ' --with-glfw=' . BUILD_ROOT_PATH;
        $args .= ' --with-glslang=' . BUILD_ROOT_PATH;
        $args .= ' --with-spirv-cross=' . BUILD_ROOT_PATH;

        // Optional: ffmpeg
        if ($this->builder->getLib('ffmpeg') !== null) {
            $args .= ' --with-ffmpeg=' . BUILD_ROOT_PATH;
        } else {
            $args .= ' --without-ffmpeg';
        }

        // Vulkan: enable if vulkan-headers are available (VMA wrapper is now
        // added to PHP_NEW_EXTENSION in patchBeforeBuildconf)
        if ($this->builder->getLib('vulkan-headers') !== null) {
            $args .= ' --with-vulkan=' . BUILD_ROOT_PATH;
        } else {
            $args .= ' --without-vulkan';
        }

        // Metal: macOS only (Objective-C source is patched into the build above)
        if (PHP_OS_FAMILY === 'Darwin') {
            $args .= ' --with-metal';
        } else {
            $args .= ' --without-metal';
        }

        // HarfBuzz: opt-in complex-script shaping + BiDi (Arabic, Thai, ...).
        // config.m4 defaults --with-harfbuzz to "no", so omitting it keeps the
        // old behaviour; we only pass it when the harfbuzz lib was built.
        if ($this->builder->getLib('harfbuzz') !== null) {
            $args .= ' --with-harfbuzz=' . BUILD_ROOT_PATH;
        }

        return $args;
    }

    public function getWindowsConfigureArg(bool $shared = false): string
    {
        $args = '--enable-vio --with-glslang --with-spirv-cross';
        $args .= ' --with-d3d11 --with-d3d12';

        // Always pass --with-glfw. vio's ARG_WITH("glfw") in config.w32
        // coexists with glfw ext's ARG_ENABLE("glfw") - both are kept in
        // configure_args[] and contribute to the shared PHP_GLFW global.
        // vio's detection block reassigns PHP_GLFW="yes" to PHP_PHP_BUILD,
        // so the buildroot path is searched for headers/libs.
        $args .= ' --with-glfw';

        // Same flow for vulkan: ARG_WITH coexists with vulkan ext's
        // registration. vio's detection block reassigns "yes" to
        // PHP_PHP_BUILD when vulkan-loader lib is present.
        if ($this->builder->getLib('vulkan-loader') !== null) {
            $args .= ' --with-vulkan';
        }

        if ($this->builder->getLib('ffmpeg') !== null) {
            $args .= ' --with-ffmpeg';
        }

        // HarfBuzz: opt-in shaping (config.w32 defaults it to "no"). A bare
        // --with-harfbuzz sets PHP_HARFBUZZ = PHP_PHP_BUILD, so vio searches the
        // buildroot include\/lib\ for hb.h + harfbuzz.lib.
        if ($this->builder->getLib('harfbuzz') !== null) {
            $args .= ' --with-harfbuzz';
        }

        return $args;
    }
}
