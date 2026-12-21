# Draws social-preview.png (1280x640), the picture for GitHub's "Social preview" (Settings > General).
# Needs Windows PowerShell or PowerShell 7 on Windows (System.Drawing); the fonts are Segoe UI.
# Run: powershell -File .design/social-preview.ps1
Add-Type -AssemblyName System.Drawing
$out = Join-Path $PSScriptRoot 'social-preview.png'
$bmp = New-Object System.Drawing.Bitmap 1280,640
$g = [System.Drawing.Graphics]::FromImage($bmp)
$g.SmoothingMode='AntiAlias'; $g.TextRenderingHint='AntiAliasGridFit'
$g.Clear([System.Drawing.ColorTranslator]::FromHtml('#14191f'))
$amber=[System.Drawing.ColorTranslator]::FromHtml('#e0a13d')
$card=[System.Drawing.ColorTranslator]::FromHtml('#1b232c')
# the rounded card, 400 px, with the mark in its middle
$r=24; $x=100; $y=110; $w=400
$gp=New-Object System.Drawing.Drawing2D.GraphicsPath
$gp.AddArc($x,$y,2*$r,2*$r,180,90); $gp.AddArc($x+$w-2*$r,$y,2*$r,2*$r,270,90)
$gp.AddArc($x+$w-2*$r,$y+$w-2*$r,2*$r,2*$r,0,90); $gp.AddArc($x,$y+$w-2*$r,2*$r,2*$r,90,90); $gp.CloseFigure()
$g.FillPath((New-Object System.Drawing.SolidBrush $card),$gp)
# the mark of favicon.svg (24 units): the button, its four holes, the cross stitch
$s=18.0; $ox=300-12*$s; $oy=310-12*$s
$pen=New-Object System.Drawing.Pen $amber,([single](1.4*$s))
$g.DrawEllipse($pen,[single]($ox+3*$s),[single]($oy+3*$s),[single](18*$s),[single](18*$s))
$pen2=New-Object System.Drawing.Pen $amber,([single](0.9*$s))
foreach($c in @(@(8.6,8.6),@(15.4,8.6),@(8.6,15.4),@(15.4,15.4))){
  $g.DrawEllipse($pen2,[single]($ox+($c[0]-1.8)*$s),[single]($oy+($c[1]-1.8)*$s),[single](3.6*$s),[single](3.6*$s)) }
$pen3=New-Object System.Drawing.Pen $amber,([single](1.2*$s)); $pen3.StartCap='Round'; $pen3.EndCap='Round'
$g.DrawLine($pen3,[single]($ox+8.6*$s),[single]($oy+15.4*$s),[single]($ox+15.4*$s),[single]($oy+8.6*$s))
$g.DrawLine($pen3,[single]($ox+15.4*$s),[single]($oy+15.4*$s),[single]($ox+8.6*$s),[single]($oy+8.6*$s))
# the texts
$white=New-Object System.Drawing.SolidBrush ([System.Drawing.ColorTranslator]::FromHtml('#f2f4f3'))
$muted=New-Object System.Drawing.SolidBrush ([System.Drawing.ColorTranslator]::FromHtml('#8d9aa5'))
$ab=New-Object System.Drawing.SolidBrush $amber
$f1=New-Object System.Drawing.Font 'Segoe UI',80,([System.Drawing.FontStyle]::Bold),'Pixel'
$f2=New-Object System.Drawing.Font 'Segoe UI',38,([System.Drawing.FontStyle]::Regular),'Pixel'
$f3=New-Object System.Drawing.Font 'Segoe UI',27,([System.Drawing.FontStyle]::Bold),'Pixel'
$g.DrawString('ThreadCare',$f1,$white,596,170)
$g.DrawString("Update management for`nJoomla and WordPress sites",$f2,$muted,602,290)
$g.DrawString([string]::Join('   '+[char]0x00B7+'   ',@('Overview','Updates by rule','Backup first')),$f3,$ab,602,425)
$g.FillRectangle($ab,0,632,1280,8)
$bmp.Save($out,[System.Drawing.Imaging.ImageFormat]::Png)
