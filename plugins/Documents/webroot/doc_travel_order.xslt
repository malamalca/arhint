<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
	<xsl:output method="html" version="1.0" encoding="UTF-8" indent="yes"/>
	<xsl:param name="header"/>
	<xsl:param name="footer"/>

	<xsl:template match="/TravelOrders/TravelOrder">
		<html>
			<head>
				<meta name="viewport" content="width=device-width, user-scalable=no, initial-scale=1.0, minimum-scale=1.0"/>
				<title>
					<xsl:value-of select="concat('Potni nalog ', No, ' - ', Title)"/>
				</title>
				<style type="text/css">
					body {
						font-family: Arial, sans-serif;
						font-size: 8pt;
						color: #111;
						margin: 0;
						padding: 0;
					}
					#print-area {
						padding: 0;
					}
					#header1, #footer1 {
						width: 100%;
					}
					h1.doc-title {
						font-size: 11pt;
						margin: 0.3cm 0 0.2cm 0;
						border-bottom: 2px solid #333;
						padding-bottom: 3px;
					}
					h2.section-title {
						font-size: 9pt;
						margin: 0.4cm 0 0.15cm 0;
						border-bottom: 1px solid #aaa;
						padding-bottom: 2px;
					}
					table.basics {
						width: 100%;
						border-collapse: collapse;
						table-layout: fixed;
					}
					table.basics td {
						padding: 1px 3px;
						vertical-align: top;
						word-wrap: break-word;
					}
					table.basics td.label {
						width: 28%;
						font-weight: bold;
						color: #444;
					}
					table.basics td.value {
						width: 22%;
					}
					table.items {
						width: 100%;
						border-collapse: collapse;
						table-layout: fixed;
						margin-top: 0.15cm;
					}
					table.items th {
						background-color: #e8e8e8;
						border: 1px solid #ccc;
						padding: 2px 3px;
						text-align: left;
						font-size: 7pt;
						word-wrap: break-word;
					}
					table.items th.right {
						text-align: right;
					}
					table.items td {
						border: 1px solid #ddd;
						padding: 2px 3px;
						vertical-align: top;
						font-size: 7pt;
						word-wrap: break-word;
					}
					table.items td.right {
						text-align: right;
					}
					table.items tr.total-row td {
						background-color: #f0f0f0;
						font-weight: bold;
					}
					.descript-block {
						margin-top: 0.2cm;
						padding: 3px 5px;
						background-color: #f9f9f9;
						border: 1px solid #e0e0e0;
					}
					p.doc-subtitle {
						margin: 0 0 0.2cm 0;
						color: #444;
					}
					.draft-watermark {
						position: fixed;
						top: 38%;
						left: 0;
						width: 100%;
						text-align: center;
						-webkit-transform: rotate(-45deg);
						transform: rotate(-45deg);
						font-size: 90pt;
						font-weight: bold;
						color: rgba(180, 0, 0, 0.12);
						white-space: nowrap;
						z-index: 9999;
						pointer-events: none;
						letter-spacing: 0.15em;
					}
				</style>
			</head>
			<body>
				<xsl:if test="Status = 'waiting_approval' or Status = 'waiting_processing'">
					<div class="draft-watermark">OSNUTEK</div>
				</xsl:if>
				<div id="print-area">
					<xsl:if test="string-length($header) &gt; 0">
						<div id="header1">
							<xsl:value-of select="$header" disable-output-escaping="yes"/>
						</div>
					</xsl:if>

					<div id="content">
						<h1 class="doc-title">
							<xsl:value-of select="concat('Potni nalog št. ', No)"/>
						</h1>

						<table class="basics">
							<tr>
								<td class="label">Datum izdaje:</td>
								<td class="value">
									<xsl:call-template name="format_date">
										<xsl:with-param name="date" select="DatIssue"/>
									</xsl:call-template>
								</td>
								<td class="label">Datum potovanja:</td>
								<td class="value">
									<xsl:call-template name="format_date">
										<xsl:with-param name="date" select="DatTask"/>
									</xsl:call-template>
								</td>
							</tr>
							<tr>
								<td class="label">Kraj:</td>
								<td class="value"><xsl:value-of select="Location"/></td>
								<td class="label">Stanje:</td>
								<td class="value">
									<xsl:choose>
										<xsl:when test="Status = 'draft'">Osnutek</xsl:when>
										<xsl:when test="Status = 'waiting_approval'">Čaka na odobritev</xsl:when>
										<xsl:when test="Status = 'declined'">Zavrnjen</xsl:when>
										<xsl:when test="Status = 'approved'">Odobren</xsl:when>
										<xsl:when test="Status = 'waiting_processing'">Čaka na obračun</xsl:when>
										<xsl:when test="Status = 'cancelled'">Storniran</xsl:when>
										<xsl:when test="Status = 'completed'">Zaključen</xsl:when>
										<xsl:otherwise><xsl:value-of select="Status"/></xsl:otherwise>
									</xsl:choose>
								</td>
							</tr>
							<tr>
								<td class="label">Zaposleni:</td>
								<td class="value"><xsl:value-of select="Employee"/></td>
								<td class="label">Namen:</td>
								<td class="value"><xsl:value-of select="Purpose"/></td>
							</tr>
							<tr>
								<td class="label">Odhod:</td>
								<td>
									<xsl:call-template name="format_datetime">
										<xsl:with-param name="dt" select="Departure"/>
									</xsl:call-template>
								</td>
								<td class="label">Prihod:</td>
								<td>
									<xsl:call-template name="format_datetime">
										<xsl:with-param name="dt" select="Arrival"/>
									</xsl:call-template>
								</td>
							</tr>
							<xsl:if test="string-length(Vehicle/Registration) &gt; 0 or string-length(Vehicle/Title) &gt; 0">
								<tr>
									<td class="label">Vozilo:</td>
									<td colspan="3">
										<xsl:value-of select="Vehicle/Title"/>
										<xsl:if test="string-length(Vehicle/Title) &gt; 0 and string-length(Vehicle/Registration) &gt; 0">
											<xsl:text> – </xsl:text>
										</xsl:if>
										<xsl:value-of select="Vehicle/Registration"/>
										<xsl:if test="string-length(Vehicle/Owner) &gt; 0">
											<xsl:text> (</xsl:text>
											<xsl:value-of select="Vehicle/Owner"/>
											<xsl:text>)</xsl:text>
										</xsl:if>
									</td>
								</tr>
							</xsl:if>
							<xsl:if test="string-length(Advance) &gt; 0">
								<tr>
									<td class="label">Akontacija:</td>
									<td><xsl:value-of select="Advance"/></td>
									<td class="label">Datum akontacije:</td>
									<td>
										<xsl:call-template name="format_date">
											<xsl:with-param name="date" select="DatAdvance"/>
										</xsl:call-template>
									</td>
								</tr>
							</xsl:if>
						</table>

						<p>Prevoz: <xsl:value-of select="Transport"/></p>
						<xsl:if test="Cancellation != ''"><p>Razlog storna: <xsl:value-of select="Cancellation"/></p></xsl:if>
						<xsl:if test="SignedById != ''"><p>Potrdil: <xsl:value-of select="SignedById"/> · <xsl:value-of select="SignedAt"/></p></xsl:if>
						<!-- DESCRIPTION -->
					<xsl:if test="string-length(Title) &gt; 0">
						<h2 class="section-title">Opis naloge</h2>
						<div class="descript-block">
							<xsl:value-of select="Title"/>
						</div>
					</xsl:if>
					<xsl:if test="string-length(Descript) &gt; 0">
						<h2 class="section-title">Opis poti</h2>
						<div class="descript-block">
							<xsl:value-of select="Descript" disable-output-escaping="yes"/>
						</div>
					</xsl:if>

						<!-- APPROVAL / PROCESSING -->
					<xsl:if test="string-length(EnteredBy) &gt; 0 or string-length(ApprovedBy) &gt; 0 or string-length(ProcessedBy) &gt; 0">
						<h2 class="section-title">Potek odobritve</h2>
						<table class="basics">
							<xsl:if test="string-length(EnteredBy) &gt; 0">
								<tr>
									<td class="label">Vnesel:</td>
									<td>
										<xsl:value-of select="EnteredBy"/>
										<xsl:if test="string-length(EnteredAt) &gt; 0">
											<xsl:text> – </xsl:text>
											<xsl:call-template name="format_datetime">
												<xsl:with-param name="dt" select="EnteredAt"/>
											</xsl:call-template>
										</xsl:if>
									</td>
								</tr>
							</xsl:if>
								<xsl:if test="string-length(ApprovedBy) &gt; 0">
									<tr>
										<td class="label">Odobril:</td>
										<td>
											<xsl:value-of select="ApprovedBy"/>
											<xsl:if test="string-length(ApprovedAt) &gt; 0">
												<xsl:text> – </xsl:text>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="ApprovedAt"/>
												</xsl:call-template>
											</xsl:if>
										</td>
									</tr>
								</xsl:if>
								<xsl:if test="string-length(ProcessedBy) &gt; 0">
									<tr>
										<td class="label">Obračunal:</td>
										<td>
											<xsl:value-of select="ProcessedBy"/>
											<xsl:if test="string-length(ProcessedAt) &gt; 0">
												<xsl:text> – </xsl:text>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="ProcessedAt"/>
												</xsl:call-template>
											</xsl:if>
										</td>
									</tr>
								</xsl:if>
							</table>
						</xsl:if>

						<!-- MILEAGES -->
						<xsl:if test="Mileages/Mileage">
							<h2 class="section-title">Kilometrina</h2>
							<table class="items">
								<thead>
									<tr>
										<th style="width:34%">Relacija / opis</th>
										<th style="width:15%">Začetek</th>
										<th style="width:15%">Konec</th>
										<th class="right" style="width:12%">Razdalja (km)</th>
										<th class="right" style="width:12%">Cena / km</th>
										<th class="right" style="width:12%">Skupaj</th>
									</tr>
								</thead>
								<tbody>
									<xsl:for-each select="Mileages/Mileage">
										<tr>
											<td><xsl:value-of select="RoadDescription"/></td>
											<td>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="StartTime"/>
												</xsl:call-template>
											</td>
											<td>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="EndTime"/>
												</xsl:call-template>
											</td>
											<td class="right"><xsl:value-of select="DistanceKm"/></td>
											<td class="right"><xsl:value-of select="PricePerKm"/></td>
											<td class="right"><xsl:value-of select="Total"/></td>
										</tr>
									</xsl:for-each>
								</tbody>
							</table>
						</xsl:if>

						<!-- EXPENSES -->
						<xsl:if test="Expenses/Expense">
							<h2 class="section-title">Drugi stroški</h2>
							<table class="items">
								<thead>
									<tr>
										<th style="width:22%">Opis</th>
										<th style="width:11%">Vrsta</th>
										<th style="width:11%">Začetek</th>
										<th style="width:11%">Konec</th>
										<th class="right" style="width:7%">Kol.</th>
										<th class="right" style="width:8%">Cena</th>
										<th style="width:8%">Valuta</th>
										<th class="right" style="width:11%">Skupaj</th>
										<th class="right" style="width:11%">Za izplačilo (EUR)</th>
									</tr>
								</thead>
								<tbody>
									<xsl:for-each select="Expenses/Expense">
										<tr>
											<td><xsl:value-of select="Description"/>
												<xsl:if test="Evidence != ''"><br/>Dokazilo: <xsl:value-of select="Evidence"/></xsl:if>
												<xsl:if test="Destination != ''"><br/><xsl:value-of select="Destination"/></xsl:if>
												<xsl:if test="Breakfast = 1"><br/>Zajtrk vključen</xsl:if>
												<xsl:if test="Rate != ''"><br/>Tečaj: <xsl:value-of select="Rate"/> EUR · <xsl:value-of select="RateDate"/> · <xsl:value-of select="RateSource"/></xsl:if>
											</td>
											<td><xsl:value-of select="Type"/></td>
											<td>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="StartTime"/>
												</xsl:call-template>
											</td>
											<td>
												<xsl:call-template name="format_datetime">
													<xsl:with-param name="dt" select="EndTime"/>
												</xsl:call-template>
											</td>
											<td class="right"><xsl:value-of select="Quantity"/></td>
											<td class="right"><xsl:value-of select="Price"/></td>
											<td><xsl:value-of select="Currency"/></td>
											<td class="right"><xsl:value-of select="Total"/></td>
											<td class="right">
												<xsl:value-of select="ReimbursementEUR"/>
											</td>
										</tr>
									</xsl:for-each>
								</tbody>
							</table>
						</xsl:if>

						<xsl:if test="Basis != ''"><p>Podlaga: <xsl:value-of select="Basis"/></p></xsl:if>
						<xsl:if test="PayrollReviewEUR != ''"><p>Presežki in drugi stroški za pregled pri obračunu plač: <xsl:value-of select="PayrollReviewEUR"/> EUR</p></xsl:if>
						<!-- TOTALS -->
						<xsl:if test="string-length(Total) &gt; 0">
							<h2 class="section-title">Skupaj</h2>
							<table class="basics">
								<xsl:if test="string-length(NetTotal) &gt; 0">
									<tr>
										<td class="label">Skupaj brez DDV:</td>
										<td><xsl:value-of select="NetTotal"/></td>
									</tr>
								</xsl:if>
								<tr>
									<td class="label">Skupaj:</td>
								<td><xsl:value-of select="Total"/></td>
							</tr>
							<xsl:if test="string-length(TotalAdvance) &gt; 0">
								<tr>
									<td class="label">Akontacija:</td>
									<td><xsl:value-of select="TotalAdvance"/></td>
								</tr>
								<tr>
									<td class="label">Za izplačilo:</td>
									<td><strong><xsl:value-of select="TotalPayout"/></strong></td>
								</tr>
							</xsl:if>
							<xsl:if test="string-length(TotalAdvance) = 0">
								<tr>
									<td class="label">Za izplačilo:</td>
									<td><strong><xsl:value-of select="Total"/></strong></td>
								</tr>
							</xsl:if>
							</table>
						</xsl:if>
					</div>

					<xsl:if test="string-length($footer) &gt; 0">
						<div id="footer1">
							<xsl:value-of select="$footer" disable-output-escaping="yes"/>
						</div>
					</xsl:if>
				</div>
			</body>
		</html>
	</xsl:template>

	<!-- Format a Y-m-d date as d.m.Y -->
	<xsl:template name="format_date">
		<xsl:param name="date"/>
		<xsl:if test="string-length($date) &gt; 9">
			<xsl:value-of select="concat(substring($date,9,2), '.', substring($date,6,2), '.', substring($date,1,4))"/>
		</xsl:if>
	</xsl:template>

	<!-- Format an ISO 8601 datetime: show date + time portion -->
	<xsl:template name="format_datetime">
		<xsl:param name="dt"/>
		<xsl:if test="string-length($dt) &gt; 9">
			<xsl:call-template name="format_date">
				<xsl:with-param name="date" select="$dt"/>
			</xsl:call-template>
			<xsl:if test="string-length($dt) &gt; 10">
				<xsl:text> </xsl:text>
				<xsl:value-of select="substring($dt,12,5)"/>
			</xsl:if>
		</xsl:if>
	</xsl:template>

	<xsl:template match="text()"/>
</xsl:stylesheet>
