package com.example.temporal.operations;

import java.util.*;
import java.util.regex.Pattern;
import java.nio.charset.StandardCharsets;
import java.security.*;

record ChunkPlanner(int target, int max, int previous, int next, int window, double expansion) {
    record Chunk(int index,int start,int end,String sourceHash) {
        String id() { return index+"-"+start+"-"+end+"-"+sourceHash; }
    }
    static String hash(String text) {
        try {
            return HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256")
                    .digest(text.getBytes(StandardCharsets.UTF_8)));
        } catch (NoSuchAlgorithmException e) { throw new AssertionError(e); }
    }

    // Quarter-token units. Reserve extra room for non-Latin scripts and symbols.
    static int cost(int c) {
        return c < 128 ? (Character.isLetter(c) ? 2 : 3) : c < 2048 ? 4 : c < 65536 ? 8 : 16;
    }
    static int tokens(String s) { return (s.codePoints().map(ChunkPlanner::cost).sum()+3)/4; }
    static int walk(String s,int pos,int budget,int direction) {
        int left = budget*4;
        while (direction>0 ? pos<s.length() : pos>0) {
            int cp = direction>0 ? s.codePointAt(pos) : s.codePointBefore(pos);
            if ((left-=cost(cp))<0) break;
            pos+=direction*Character.charCount(cp);
        }
        return pos;
    }
    static final List<Pattern> breaks = List.of(
            Pattern.compile("(?imu)^(?:chapter|capítulo|chapitre|فصل|book|part)\\s+"),
            Pattern.compile("(?m)^(?:#{1,6} |\\*{3,}|-{3,})"),
            Pattern.compile("\\R\\h*\\R+"), Pattern.compile("[.!?؟。…][\"»’]?\\s+"),
            Pattern.compile("\\s+"));

    static int boundary(String s,int start,int goal,int end) {
        for (int i=0;i<breaks.size();i++) {
            var matcher=breaks.get(i).matcher(s).region(start,end).useAnchoringBounds(false);
            int best=start;
            while (matcher.find()) {
                int at=i<2 ? matcher.start() : matcher.end();
                if (at-start<(goal-start)/2 || at<=start) continue;
                if (best==start || Math.abs(at-goal)<Math.abs(best-goal)) best=at;
                if (at>=goal) break;
            }
            if (best>start) return best;
        }
        return goal;
    }
    List<Chunk> plan(String s,ArchivedTranslation archive,int overhead) {
        int cap=Math.min(max,(int)((window-overhead-previous-next)/(1+expansion)));
        if (cap<16) throw new IllegalArgumentException("Insufficient translation context window");
        List<Chunk> chunks=new ArrayList<>();
        for (int a=0;a<s.length();) {
            int hard=walk(s,a,cap,1);
            int end=archive.limit(a,hard);
            int goal=Math.min(end,walk(s,a,Math.min(cap,target),1));
            int b=end==s.length() || end<hard
                    ? end : boundary(s,a,goal,end);
            if (b<=a) throw new IllegalStateException("Empty source range");
            chunks.add(new Chunk(chunks.size(),a,b,hash(s.substring(a,b))));
            a=b;
        }
        return chunks;
    }
}
