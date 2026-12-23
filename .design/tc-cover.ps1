# Draws tc-cover.jpg (1600x700), the header image for the product page, laid out like ThreadSafe's ts-cover.jpg.
# Needs PowerShell on Windows (System.Drawing). Font: Noto Sans if installed, else Segoe UI.
# Run: powershell -File .design/tc-cover.ps1
Add-Type -AssemblyName System.Drawing
$out = Join-Path $PSScriptRoot 'tc-cover.jpg'
$bmp = New-Object System.Drawing.Bitmap 1600,700
$g = [System.Drawing.Graphics]::FromImage($bmp)
$g.SmoothingMode='AntiAlias'; $g.TextRenderingHint='AntiAliasGridFit'
function Get-Color($hex) { [System.Drawing.ColorTranslator]::FromHtml($hex) }
$g.Clear((Get-Color '#3c4b5f'))
$amber = Get-Color '#e0a13d'
# the dark card
$r=16; $x=102; $y=102; $w=492
$gp=New-Object System.Drawing.Drawing2D.GraphicsPath
$gp.AddArc($x,$y,2*$r,2*$r,180,90); $gp.AddArc($x+$w-2*$r,$y,2*$r,2*$r,270,90)
$gp.AddArc($x+$w-2*$r,$y+$w-2*$r,2*$r,2*$r,0,90); $gp.AddArc($x,$y+$w-2*$r,2*$r,2*$r,90,90); $gp.CloseFigure()
$g.FillPath((New-Object System.Drawing.SolidBrush (Get-Color '#1b232c')),$gp)
$g.DrawPath((New-Object System.Drawing.Pen (Get-Color '#6a7784'),2),$gp)
# the mark of favicon.svg (24 units) in the middle of the card
$s=20.0; $ox=348-12*$s; $oy=348-12*$s
$pen=New-Object System.Drawing.Pen $amber,([single](1.4*$s))
$g.DrawEllipse($pen,[single]($ox+3*$s),[single]($oy+3*$s),[single](18*$s),[single](18*$s))
$pen2=New-Object System.Drawing.Pen $amber,([single](0.9*$s))
foreach($c in @(@(8.6,8.6),@(15.4,8.6),@(8.6,15.4),@(15.4,15.4))){
  $g.DrawEllipse($pen2,[single]($ox+($c[0]-1.8)*$s),[single]($oy+($c[1]-1.8)*$s),[single](3.6*$s),[single](3.6*$s)) }
$pen3=New-Object System.Drawing.Pen $amber,([single](1.2*$s)); $pen3.StartCap='Round'; $pen3.EndCap='Round'
$g.DrawLine($pen3,[single]($ox+8.6*$s),[single]($oy+15.4*$s),[single]($ox+15.4*$s),[single]($oy+8.6*$s))
$g.DrawLine($pen3,[single]($ox+15.4*$s),[single]($oy+15.4*$s),[single]($ox+8.6*$s),[single]($oy+8.6*$s))
# the texts
$family = if ((New-Object System.Drawing.Text.InstalledFontCollection).Families.Name -contains 'Noto Sans') { 'Noto Sans' } else { 'Segoe UI' }
$big   = New-Object System.Drawing.Font $family,140,([System.Drawing.FontStyle]::Bold),'Pixel'
$small = New-Object System.Drawing.Font $family,60,([System.Drawing.FontStyle]::Bold),'Pixel'
$gold  = New-Object System.Drawing.SolidBrush $amber
$paper = New-Object System.Drawing.SolidBrush (Get-Color '#fbf3e4')
$format = [System.Drawing.StringFormat]::GenericTypographic
$g.DrawString('Thread',$big,$gold,[single]662,[single]133,$format)
$g.DrawString('Care',$big,$gold,[single]662,[single]288,$format)
$g.DrawString('Making updates safely',$small,$paper,[single]666,[single]462,$format)
$jpeg = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object MimeType -eq 'image/jpeg'
$quality = New-Object System.Drawing.Imaging.EncoderParameters 1
$quality.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter ([System.Drawing.Imaging.Encoder]::Quality),92L
$bmp.Save($out,$jpeg,$quality)
