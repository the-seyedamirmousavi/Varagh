package com.example.temporal.operations;
import org.apache.pdfbox.Loader;
import org.apache.pdfbox.text.*;
import java.util.*;
import java.io.*;
import java.text.Normalizer;
class Lines extends PDFTextStripper {
 TreeMap<Integer,List<TextPosition>> rows=new TreeMap<>();
 protected void processTextPosition(TextPosition p){rows.computeIfAbsent(Math.round(p.getYDirAdj()/2),k->new ArrayList<>()).add(p);}
 public static void main(String[] args)throws Exception{
 for(String n:args)try(var doc=Loader.loadPDF(new File("target/uniform/"+n+"/fa.pdf"))){
 System.out.println(n+" "+doc.getNumberOfPages());
 for(int i:new int[]{60,160}){
 if(i>doc.getNumberOfPages())continue;
 Lines l=new Lines(); l.setStartPage(i);l.setEndPage(i);l.getText(doc);
 int j=0;
 for(var row:l.rows.values()){
 row.sort(Comparator.comparingDouble(TextPosition::getXDirAdj).reversed());
 var a=row.getFirst();StringBuilder b=new StringBuilder();for(var p:row)b.append(p.getUnicode());
 if(++j<=3||j==l.rows.size())System.out.printf("%d %.0f %.0f %.1f %s%n",i,a.getXDirAdj(),a.getYDirAdj(),a.getFontSizeInPt(),Normalizer.normalize(b,Normalizer.Form.NFKC));
 }
 }
 }
 }
}

